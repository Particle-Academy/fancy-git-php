<?php

declare(strict_types=1);

namespace FancyGit\Tests;

use FancyGit\Error\GitErrorCode;
use FancyGit\Error\GitException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Error-message redaction, in both directions.
 *
 * The cases live in `tests/fixtures/redaction-cases.json`, a byte-for-byte copy
 * of the one fancy-git-js's redaction.test.ts reads, so the two runtimes are
 * held to the same table. `{}` splits token-shaped fakes so secret scanners do
 * not flag the file, and is removed here before use.
 */
final class RedactionTest extends TestCase
{
    /** @return array{redacts: list<array{id: string, input: string, expected: string}>, keeps: list<array{id: string, input: string}>} */
    private static function table(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/fixtures/redaction-cases.json'), true, 16, JSON_THROW_ON_ERROR);
    }

    private static function unsplit(string $value): string
    {
        return str_replace('{}', '', $value);
    }

    /** @return iterable<string, array{string, string}> */
    public static function secrets(): iterable
    {
        foreach (self::table()['redacts'] as $case) {
            yield $case['id'] => [self::unsplit($case['input']), self::unsplit($case['expected'])];
        }
    }

    /** @return iterable<string, array{string}> */
    public static function ordinaryText(): iterable
    {
        foreach (self::table()['keeps'] as $case) {
            yield $case['id'] => [self::unsplit($case['input'])];
        }
    }

    #[DataProvider('secrets')]
    public function test_it_redacts_a_real_secret(string $input, string $expected): void
    {
        $redacted = GitException::redact($input);

        self::assertSame($expected, $redacted);
        self::assertStringContainsString('[REDACTED]', $redacted);
    }

    #[DataProvider('ordinaryText')]
    public function test_it_keeps_ordinary_provider_text_intact(string $input): void
    {
        self::assertSame($input, GitException::redact($input));
    }

    /**
     * Text from git and from remote servers is not ours. Redaction must finish
     * quickly on it, and must never give the message back with the secret in it.
     */
    #[DataProvider('hostileText')]
    public function test_it_stays_redacted_and_fast_on_hostile_text(string $hostile): void
    {
        $secret = 'hunter2-not-a-shape';
        $message = "Authorization: Bearer {$secret}\n{$hostile}\npassword={$secret}";

        // Without the JIT, PCRE counts backtracking against pcre.backtrack_limit and
        // gives up; that is the path that once returned the message unredacted. Each
        // mode runs in a child, because PHP caches a compiled pattern with its JIT
        // choice, and with a hard timeout, because a quadratic pattern never reports.
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'fancy-git-redact-'.bin2hex(random_bytes(6));
        mkdir($dir);
        $in = $dir.DIRECTORY_SEPARATOR.'in.txt';
        $out = $dir.DIRECTORY_SEPARATOR.'out.txt';
        file_put_contents($in, $message);
        try {
            foreach (['1', '0'] as $mode) {
                if (is_file($out)) {
                    unlink($out);
                }
                $process = new Process([PHP_BINARY, '-d', "pcre.jit={$mode}", __DIR__.'/fixtures/redact-child.php', $in, $out]);
                $process->setTimeout(30);
                $process->run();

                self::assertSame(0, $process->getExitCode(), "pcre.jit={$mode}: ".$process->getErrorOutput());
                self::assertLessThan(3.0, (float) $process->getOutput(), "pcre.jit={$mode}");
                self::assertStringNotContainsString($secret, (string) file_get_contents($out), "pcre.jit={$mode}");
            }
        } finally {
            foreach ([$in, $out] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($dir);
        }
    }

    /** @return array<string, array{string}> */
    public static function hostileText(): array
    {
        return [
            'a-' => [str_repeat('a-', 400000)],
            'a' => [str_repeat('a', 800000)],
            'https://' => [str_repeat('https://', 100000)],
            '://' => [str_repeat('://', 200000)],
            'https://a:' => [str_repeat('https://a:', 80000)],
            'bearer ' => [str_repeat('bearer ', 100000)],
            'authorization:' => [str_repeat('authorization:', 60000)],
            'spaces' => [str_repeat(' ', 800000)],
            'at signs' => [str_repeat('@', 800000)],
            'userinfo' => ['https://'.str_repeat('a@', 400000)],
            'bearer then spaces' => ['bearer'.str_repeat(' ', 800000)],
            'gl' => [str_repeat('gl', 400000)],
            'private-token then spaces' => ['private-token'.str_repeat(' ', 800000)],
        ];
    }

    public function test_it_never_returns_the_raw_message_when_a_pattern_fails(): void
    {
        $limit = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');
        try {
            $redacted = GitException::redact('fatal: password=hunter2-not-a-shape rejected');
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
            ini_set('pcre.jit', (string) $jit);
        }

        self::assertStringNotContainsString('hunter2', $redacted);
        self::assertStringStartsWith('[REDACTED', $redacted);
    }

    public function test_it_is_applied_to_every_git_exception_message(): void
    {
        $token = self::unsplit('gl{}pat-FAKEfakeFAKEfake1234');

        self::assertSame('PRIVATE-TOKEN: [REDACTED]', (new GitException(GitErrorCode::Auth, "PRIVATE-TOKEN: {$token}"))->getMessage());
        self::assertStringNotContainsString($token, GitException::fromOutput("fatal: Authentication failed for 'https://oauth2:{$token}@gitlab.com/a/b.git/'")->getMessage());
        self::assertSame('Token scope insufficient', (new GitException(GitErrorCode::Auth, 'Token scope insufficient'))->getMessage());
    }
}
