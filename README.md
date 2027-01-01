# Fancy Git for PHP

Framework-agnostic local Git operations and normalized provider contracts.

```php
use FancyGit\GitRepository;

$repository = new GitRepository(getcwd());
$status = $repository->status();
```

The core runs the `git` it finds on an absolute `PATH` entry, once per process.
The current directory and the repository are never searched, and a batch-file
`git` is not run: if nothing else is on `PATH` you get a `GitException` with code
`NotFound`. It uses Symfony Process on POSIX and starts the program directly with
`proc_open` on Windows, so no `cmd.exe` is involved. To use a particular git, give
`GitRepository` your own `ProcessRunner`, or call `SymfonyProcessRunner::run()`
with an absolute path. GitHub, GitLab, and Bitbucket clients live in separate
adapter packages.

Hooks are off by default, because a hook is a program the repository itself names.
For a repository you trust that needs them (Git LFS does, to upload files on
`push()`), give `GitRepository` a `new SymfonyProcessRunner(allowHooks: true)`.
`SymfonyProcessRunner` also turns off `core.fsmonitor`, `log.showSignature`, the `ext::`
and `fd::` transports and password prompts. It needs git 2.31 or newer. Hooks set in
git config, which git takes from 2.54 on, are switched off by git's
`hook.<event>.enabled` setting; 2.54 itself may not have it, so use a newer one.

A `ProcessRunner` of your own gets none of this. Set `core.hooksPath=/dev/null`,
`hook.<event>.enabled=false` for each hook event, `core.fsmonitor=false`,
`log.showSignature=false`, `protocol.ext.allow=never` and `protocol.fd.allow=never`
through git's `GIT_CONFIG_COUNT` variables, and `GIT_TERMINAL_PROMPT=0`.

This does not make a repository folder from someone else safe to open. Programs its
config names for content filters (in `status()`, `diff()`, `stage()`, `checkout()`
and `pull()`), and for ssh and logins still run, because Git LFS and ordinary logins
need them. Open such a folder only in a sandbox.
