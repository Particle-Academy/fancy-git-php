<?php

declare(strict_types=1);

namespace FancyGit\Tests;

use FancyGit\Error\GitException;
use FancyGit\GitRepository;
use PHPUnit\Framework\TestCase;

final class GitRepositoryTest extends TestCase
{
    public function test_it_rejects_ext_transport_remotes_without_invoking_git(): void
    {
        $runner = new StubProcessRunner;
        $repo = new GitRepository('.', $runner);

        foreach (['fetch', 'pull', 'push'] as $method) {
            try {
                $repo->{$method}('ext::sh -c id');
                self::fail("{$method} should reject an ext:: remote");
            } catch (GitException $e) {
                self::assertStringContainsString('transport helper', $e->getMessage());
            }
        }
        self::assertSame([], $runner->calls);
    }

    public function test_it_rejects_option_like_refs_and_remotes_without_invoking_git(): void
    {
        $runner = new StubProcessRunner;
        $repo = new GitRepository('.', $runner);

        $cases = [
            fn () => $repo->fetch('--upload-pack=touch pwned'),
            fn () => $repo->push('--receive-pack=x'),
            fn () => $repo->log('--output=/tmp/x'),
            fn () => $repo->diff('--output=/tmp/x'),
            fn () => $repo->checkout('--orphan'),
        ];
        foreach ($cases as $case) {
            try {
                $case();
                self::fail('expected a GitException for an option-like value');
            } catch (GitException $e) {
                self::assertStringContainsString('command-line option', $e->getMessage());
            }
        }
        self::assertSame([], $runner->calls);
    }

    public function test_it_hardens_git_against_the_ext_transport_on_a_normal_remote(): void
    {
        $runner = new StubProcessRunner(['']);
        (new GitRepository('.', $runner))->fetch('origin');

        $call = $runner->calls[0];
        self::assertSame('git', $call[0]);
        self::assertSame('-c', $call[1]);
        self::assertSame('protocol.ext.allow=never', $call[2]);
        self::assertContains('fetch', $call);
        self::assertContains('origin', $call);
    }

    public function test_it_parses_porcelain_v2_status(): void
    {
        $runner = new StubProcessRunner([
            "# branch.head main\0# branch.upstream origin/main\0# branch.ab +2 -1\0".
            "1 M. N... 100644 100644 100644 a b README.md\0? new file.txt\0",
        ]);

        $status = (new GitRepository('.', $runner))->status();

        self::assertSame('main', $status->branch);
        self::assertSame(2, $status->ahead);
        self::assertSame('modified', $status->files[0]->index);
        self::assertNull($status->files[0]->worktree);
        self::assertSame('untracked', $status->files[1]->worktree);
    }

    public function test_a_proposal_never_echoes_a_credential_in_a_remote(): void
    {
        $secret = 'hunter2-not-a-shape';
        $runner = new StubProcessRunner;
        $repo = new GitRepository('.', $runner);

        $remotes = [
            "https://user:{$secret}@example.com/a/b.git" => 'https://example.com/a/b.git',
            "HTTPS://{$secret}@example.com/a/b.git" => 'HTTPS://example.com/a/b.git',
            "https://user:{$secret}@proxy@example.com/a" => 'https://example.com/a',
            "ssh://git:{$secret}@example.com/a/b" => 'ssh://git@example.com/a/b',
            "https://example.com/a?access_token={$secret}" => 'https://example.com/a?access_token=[REDACTED]',
        ];
        foreach ($remotes as $remote => $shown) {
            foreach ([
                $repo->fetch($remote, propose: true),
                $repo->pull($remote, 'main', propose: true),
                $repo->push($remote, 'main', propose: true),
            ] as $proposal) {
                $json = (string) json_encode($proposal, JSON_UNESCAPED_SLASHES);
                self::assertStringNotContainsString($secret, $json);
                self::assertSame($shown, $proposal?->arguments['remote']);
            }
        }

        foreach (['origin', 'https://example.com:8080/a/b.git', 'ssh://git@example.com:22/a/b', 'git@example.com:a/b.git', '../peer'] as $remote) {
            self::assertSame($remote, $repo->fetch($remote, propose: true)?->arguments['remote']);
            self::assertSame("Fetch {$remote}", $repo->fetch($remote, propose: true)?->summary);
        }
        self::assertSame([], $runner->calls);
    }

    public function test_proposal_mode_does_not_execute_git(): void
    {
        $runner = new StubProcessRunner;
        $proposal = (new GitRepository('.', $runner))->stage(['a.txt'], true);

        self::assertSame('stage', $proposal?->operation);
        self::assertSame([], $runner->calls);
    }
}
