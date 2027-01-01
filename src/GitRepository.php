<?php

declare(strict_types=1);

namespace FancyGit;

use FancyGit\Error\GitErrorCode;
use FancyGit\Error\GitException;
use FancyGit\Model\Commit;
use FancyGit\Model\FileChange;
use FancyGit\Model\OperationProposal;
use FancyGit\Model\RepositoryInfo;
use FancyGit\Model\WorkingTreeStatus;
use FancyGit\Process\ProcessRunner;
use FancyGit\Process\SymfonyProcessRunner;

final class GitRepository
{
    private const FIELD = "\x1f";
    private const RECORD = "\x1e";

    /**
     * log() prints text a repository's authors chose, and an author name or a
     * subject can hold FIELD or RECORD, so a commit could forge fields. A commit
     * cannot hold NUL. git spells it %x00 in the format, since an argument cannot
     * carry one. Ref names cannot hold control characters, so branches() keeps FIELD.
     */
    private const LOG_FIELD = "\0";

    public readonly string $directory;

    public function __construct(string $directory, private ?ProcessRunner $runner = null)
    {
        $this->directory = realpath($directory) ?: $directory;
        $this->runner ??= new SymfonyProcessRunner;
    }

    public function info(?float $timeout = null): RepositoryInfo
    {
        $root = trim($this->git(['rev-parse', '--show-toplevel'], $timeout));
        $bare = trim($this->git(['rev-parse', '--is-bare-repository'], $timeout)) === 'true';
        $branch = trim($this->git(['branch', '--show-current'], $timeout)) ?: null;
        try {
            $head = trim($this->git(['rev-parse', 'HEAD'], $timeout));
        } catch (\Throwable) {
            $head = null;
        }

        return new RepositoryInfo($root, $branch, $head, $bare);
    }

    public function status(?float $timeout = null): WorkingTreeStatus
    {
        // Not a bare array_filter(): that also drops "0", which is a real path when a file of that name is renamed.
        $records = array_values(array_filter(explode("\0", $this->git(['status', '--porcelain=v2', '--branch', '-z'], $timeout)), static fn (string $record): bool => $record !== ''));
        $branch = $upstream = null;
        $ahead = $behind = 0;
        $files = [];

        for ($i = 0, $count = count($records); $i < $count; $i++) {
            $record = $records[$i];
            if (str_starts_with($record, '# branch.head ')) {
                $value = substr($record, 14);
                $branch = $value === '(detached)' ? null : $value;
            } elseif (str_starts_with($record, '# branch.upstream ')) {
                $upstream = substr($record, 18);
            } elseif (str_starts_with($record, '# branch.ab ') && preg_match('/\+(\d+) -(\d+)/', $record, $match)) {
                $ahead = (int) $match[1];
                $behind = (int) $match[2];
            } elseif (str_starts_with($record, '? ')) {
                $files[] = new FileChange(substr($record, 2), null, 'untracked');
            } elseif (str_starts_with($record, '1 ') || str_starts_with($record, '2 ')) {
                $parts = explode(' ', $record);
                $xy = $parts[1];
                $offset = str_starts_with($record, '2 ') ? 9 : 8;
                $path = implode(' ', array_slice($parts, $offset));
                $previous = str_starts_with($record, '2 ') ? ($records[++$i] ?? null) : null;
                $files[] = new FileChange($path, $this->change($xy[0]), $this->change($xy[1]), $previous);
            } elseif (str_starts_with($record, 'u ')) {
                $files[] = new FileChange(implode(' ', array_slice(explode(' ', $record), 10)), 'conflicted', 'conflicted');
            }
        }

        return new WorkingTreeStatus($branch, $upstream, $ahead, $behind, $files, $files === []);
    }

    /** @return list<Commit> */
    public function log(?string $ref = null, int $limit = 50, int $skip = 0, ?float $timeout = null): array
    {
        $format = implode('%x00', ['%H', '%h', '%P', '%an', '%ae', '%aI', '%s']).self::RECORD;
        $args = ['log', "--format={$format}", "--max-count={$limit}", "--skip={$skip}"];
        if ($ref !== null) {
            self::assertNotOption($ref, 'log ref');
            $args[] = $ref;
        }

        return array_map(static function (string $record): Commit {
            [$id, $shortId, $parents, $authorName, $authorEmail, $authoredAt, $subject] = self::fields($record, self::LOG_FIELD, 7);

            return new Commit($id, $shortId, $parents === '' ? [] : explode(' ', $parents), $authorName, $authorEmail, $authoredAt, $subject);
        }, self::records($this->git($args, $timeout)));
    }

    /** @param list<string> $paths */
    public function stage(array $paths, bool $propose = false, ?float $timeout = null): ?OperationProposal
    {
        if ($propose) {
            return new OperationProposal('stage', ['paths' => $paths], sprintf('Stage %d path(s)', count($paths)));
        }
        $this->git(['add', '--', ...$paths], $timeout);

        return null;
    }

    /** @param list<string> $paths */
    public function unstage(array $paths, bool $propose = false, ?float $timeout = null): ?OperationProposal
    {
        if ($propose) {
            return new OperationProposal('unstage', ['paths' => $paths], sprintf('Unstage %d path(s)', count($paths)));
        }
        $this->git(['restore', '--staged', '--', ...$paths], $timeout);

        return null;
    }

    /** @return array{patch:string,files:list<string>} */
    public function diff(?string $from = null, ?string $to = null, bool $staged = false, array $paths = [], ?float $timeout = null): array
    {
        // --date-order changes nothing in a diff, but `git diff --no-index` rejects
        // it. git switches to that mode by itself when two arguments point outside
        // the repository, which would make this method a way to read any file on the
        // machine, so the option pins every call to the repository.
        // --no-textconv: a repository's config can name a textconv program.
        // --submodule=short: git's default. The inline format starts a second git
        // in the submodule, which these options do not reach.
        $args = ['diff', '--no-ext-diff', '--binary', '--no-textconv', '--submodule=short', '--date-order'];
        if ($staged) {
            $args[] = '--cached';
        }
        foreach ([$from, $to] as $ref) {
            if ($ref !== null) {
                self::assertNotOption($ref, 'diff ref');
                $this->assertInsideDirectory($ref, 'diff ref');
                $args[] = $ref;
            }
        }
        if ($paths !== []) {
            foreach ($paths as $path) {
                $this->assertInsideDirectory((string) $path, 'diff path');
            }
            array_push($args, '--', ...$paths);
        }
        $patch = $this->git($args, $timeout);

        return ['patch' => $patch, 'files' => self::diffFiles($patch)];
    }

    /**
     * The files a patch changes, by the name each has afterwards.
     *
     * `diff --git a/X b/Y` cannot be split at ` b/`, because a path may contain
     * it. A rename or a copy names its target on a line of its own; in every
     * other header both halves are the same path, so its length says where it
     * splits. Every line of a file's content starts with a space, `+` or `-`,
     * so none of it can pass for one of these lines.
     *
     * @return list<string>
     */
    private static function diffFiles(string $patch): array
    {
        preg_match_all('/^(diff --git|rename to|copy to) (.*)$/m', $patch, $lines, PREG_SET_ORDER);
        $files = [];
        foreach ($lines as [, $kind, $text]) {
            if ($kind !== 'diff --git') {
                $files[array_key_last($files)] = $text;

                continue;
            }
            $path = substr($text, 2, intdiv(strlen($text) - 5, 2));
            $files[] = $text === "a/{$path} b/{$path}" ? $path : null;
        }

        // A path git writes in quotes is left out, as AGENTS.md says.
        return array_values(array_filter($files, static fn (?string $file): bool => $file !== null && ! str_starts_with($file, '"')));
    }

    /** @return list<array{name:string,current:bool,remote:bool,target:string,upstream?:string}> */
    public function branches(?float $timeout = null): array
    {
        $format = implode(self::FIELD, ['%(refname:short)', '%(HEAD)', '%(objectname)', '%(upstream:short)', '%(refname)']).self::RECORD;
        $output = $this->git(['for-each-ref', "--format={$format}", 'refs/heads', 'refs/remotes'], $timeout);

        return array_map(static function (string $record): array {
            [$name, $head, $target, $upstream, $refname] = self::fields($record, self::FIELD, 5);
            $branch = ['name' => $name, 'current' => $head === '*', 'remote' => str_starts_with($refname, 'refs/remotes/'), 'target' => $target];
            if ($upstream !== '') {
                $branch['upstream'] = $upstream;
            }

            return $branch;
        }, self::records($output));
    }

    public function checkout(string $target, bool $propose = false, ?float $timeout = null): ?OperationProposal
    {
        self::assertNotOption($target, 'checkout target');
        if ($propose) {
            return new OperationProposal('checkout', ['target' => $target], "Check out {$target}");
        }
        $this->git(['checkout', $target], $timeout);

        return null;
    }

    public function fetch(string $remote = 'origin', bool $propose = false, ?float $timeout = null): ?OperationProposal
    {
        self::assertSafeRemote($remote);
        if ($propose) {
            $shown = self::scrubRemote($remote);

            return new OperationProposal('fetch', ['remote' => $shown], "Fetch {$shown}");
        }
        $this->git(['fetch', '--progress', $remote], $timeout);

        return null;
    }

    public function pull(?string $remote = null, ?string $branch = null, bool $propose = false, ?float $timeout = null): ?OperationProposal
    {
        if ($remote !== null) {
            self::assertSafeRemote($remote);
        }
        if ($branch !== null) {
            self::assertNotOption($branch, 'branch');
        }
        if ($propose) {
            return new OperationProposal('pull', ['remote' => $remote === null ? null : self::scrubRemote($remote), 'branch' => $branch], 'Pull remote changes');
        }
        $args = ['pull', '--ff-only'];
        foreach ([$remote, $branch] as $value) {
            if ($value !== null) {
                $args[] = $value;
            }
        }
        $this->git($args, $timeout);

        return null;
    }

    public function push(string $remote = 'origin', ?string $branch = null, bool $propose = false, ?float $timeout = null): ?OperationProposal
    {
        self::assertSafeRemote($remote);
        if ($branch !== null) {
            self::assertNotOption($branch, 'branch');
        }
        if ($propose) {
            $shown = self::scrubRemote($remote);

            return new OperationProposal('push', ['remote' => $shown, 'branch' => $branch], "Push to {$shown}");
        }
        $args = ['push', '--progress', $remote];
        if ($branch !== null) {
            $args[] = $branch;
        }
        $this->git($args, $timeout);

        return null;
    }

    private function git(array $args, ?float $timeout): string
    {
        // Defense in depth: disable the `ext::` remote helper for every
        // invocation so a transport helper can never execute a command even if
        // a future call path forgets to validate its remote.
        return $this->runner->run(['git', '-c', 'protocol.ext.allow=never', '-C', $this->directory, '--no-pager', ...$args], $timeout)->stdout;
    }

    /**
     * git ends every line of a --format with its own newline, so a record really
     * ends in RECORD plus a newline: splitting on RECORD alone leaves that newline
     * behind as a row. The pair is unambiguous, because the only free text before
     * it is single-line. Nothing else is trimmed, so a record's own text survives.
     * A runner may hand back CRLF, or a final record without its newline.
     *
     * @return list<string>
     */
    private static function records(string $output): array
    {
        $output = str_replace(self::RECORD."\r\n", self::RECORD."\n", $output);
        if (str_ends_with($output, self::RECORD)) {
            $output .= "\n";
        }

        return array_values(array_filter(explode(self::RECORD."\n", $output), static fn (string $record): bool => $record !== ''));
    }

    /**
     * Limited to $count so the last field keeps any separator of its own.
     *
     * @return list<string>
     */
    private static function fields(string $record, string $separator, int $count): array
    {
        $fields = explode($separator, $record, $count);
        if (count($fields) !== $count) {
            throw new GitException(GitErrorCode::Unknown, sprintf('Unexpected git output: expected %d fields in a record, found %d.', $count, count($fields)));
        }

        return $fields;
    }

    /**
     * These packages are agent-driven: refs and remotes can be supplied by an
     * untrusted caller, so a value git would parse as an option (e.g.
     * `--output=/path`, `--upload-pack=<cmd>`) must never reach it as a
     * positional argument.
     */
    private static function assertNotOption(string $value, string $label): void
    {
        if (str_starts_with($value, '-')) {
            throw new GitException(GitErrorCode::InvalidArgument, "Refusing {$label} that resembles a command-line option: {$value}");
        }
    }

    /**
     * A remote as a proposal may show it. A proposal is made to be shown, logged
     * and passed between agents, so it never carries a credential: userinfo is
     * dropped from an http(s) URL (a lone user there is often a token), a password
     * is dropped from any other scheme's URL (`ssh://git@host` keeps its user),
     * and redact() removes the shapes it knows, such as `access_token=`.
     * String functions only, so no input can make this slow.
     */
    private static function scrubRemote(string $remote): string
    {
        $scheme = strpos($remote, '://');
        if ($scheme !== false && preg_match('/^[A-Za-z][A-Za-z0-9+.-]*$/', substr($remote, 0, $scheme)) === 1) {
            $start = $scheme + 3;
            $end = strcspn($remote, '/?#', $start) + $start;
            $authority = substr($remote, $start, $end - $start);
            $at = strrpos($authority, '@');
            if ($at !== false) {
                $userinfo = substr($authority, 0, $at);
                $http = in_array(strtolower(substr($remote, 0, $scheme)), ['http', 'https'], true);
                $colon = strpos($userinfo, ':');
                $kept = $http ? '' : ($colon === false ? $userinfo.'@' : substr($userinfo, 0, $colon).'@');
                $remote = substr($remote, 0, $start).$kept.substr($authority, $at + 1).substr($remote, $end);
            }
        }

        return GitException::redact($remote);
    }

    /**
     * A diff argument naming a file outside the repository directory is refused
     * before git sees it. Lexical only: absolute paths, and `..` segments that climb
     * out of the directory. A ref never has either (`main..feature` is one segment),
     * so refs pass. git refuses the rest itself, now that diff cannot leave the
     * repository.
     */
    private function assertInsideDirectory(string $value, string $label): void
    {
        $windows = PHP_OS_FAMILY === 'Windows';
        $base = self::segments($this->directory);
        $absolute = str_starts_with($value, '/') || str_starts_with($value, '\\') || preg_match('/^[A-Za-z]:/', $value) === 1;
        $target = $absolute ? self::segments($value) : self::segments($this->directory.'/'.$value);

        $inside = $target !== null && $base !== null && count($target) >= count($base);
        for ($i = 0; $inside && $i < count($base); $i++) {
            $inside = $windows ? strcasecmp($base[$i], $target[$i]) === 0 : $base[$i] === $target[$i];
        }
        if (! $inside) {
            throw new GitException(GitErrorCode::InvalidArgument, "Refusing {$label} outside the repository: {$value}");
        }
    }

    /** @return list<string>|null the path's segments with `.` and `..` resolved, or null if `..` climbs above the root */
    private static function segments(string $path): ?array
    {
        $segments = [];
        foreach (preg_split('/[\\\\\/]+/', $path) ?: [] as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($segments === []) {
                    return null;
                }
                array_pop($segments);

                continue;
            }
            $segments[] = $segment;
        }

        return $segments;
    }

    /**
     * Reject a remote using a git remote-helper transport that can execute a
     * local command (`ext::sh -c …`, `fd::…`) — the classic git-wrapper RCE —
     * on top of the option check.
     */
    private static function assertSafeRemote(string $remote, string $label = 'remote'): void
    {
        self::assertNotOption($remote, $label);
        if (preg_match('/^(ext|fd)::/i', $remote) === 1) {
            throw new GitException(GitErrorCode::InvalidArgument, "Refusing {$label} using a disallowed transport helper: {$remote}");
        }
    }

    private function change(string $code): ?string
    {
        return match ($code) {
            '.' => null,
            'A' => 'added',
            'M' => 'modified',
            'D' => 'deleted',
            'R' => 'renamed',
            'C' => 'copied',
            'U' => 'conflicted',
            '?' => 'untracked',
            default => 'conflicted',
        };
    }
}
