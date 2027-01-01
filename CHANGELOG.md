# Changelog

All notable changes to `particle-academy/fancy-git` are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

> **Pre-1.0: breaking changes land in MINOR releases.** Read the entry, not the
> version number.

> **History before 0.2.0 is not recorded here.** This file starts at the release
> that introduced it; earlier versions are described by their git tags.

## [Unreleased]

## [0.2.2] - 2027-01-01

Backport of security fixes to the kit 0.4 maintenance line.

### Security

- **Git hooks no longer run by default. This can change behaviour.** A hook is a
  program the repository itself names, so `SymfonyProcessRunner` now turns hooks
  off for every command, including hooks set in your own git config. It also turns
  off `core.fsmonitor`, diff `textconv` programs and signature checks in `log()`,
  refuses the `fd::` transport, and never stops to ask for a password.

  **What you must do:**
  - If you need hooks during `checkout()`, `pull()` and `push()`, pass
    `new SymfonyProcessRunner(allowHooks: true)` to `GitRepository`, only for
    repositories you trust.
  - If you use Git LFS, you need that too: without hooks, `push()` does not upload
    the LFS files.
  - Use git 2.31 or newer. Older versions ignore these settings. If you have git 2.54,
    move to a newer one: 2.54 may still run hooks that are set in git config.
  - If you set `diff.submodule` in your git config, `diff()` no longer uses it. It
    always shows a submodule as its old and new commit.
  - If you wrote your own `ProcessRunner`, it does not get these settings. Set them
    there yourself; the README lists them.

  This does not make a repository folder from someone else safe to open. Content
  filters, and the ssh, signing and login programs its config names, still run.

- **`GitRepository::diff()` stays inside the repository.** A ref or path that leads
  outside the directory you gave `GitRepository` is refused with
  `InvalidArgument`.

  **What you must do:** nothing, unless you pass paths relative to a parent of that
  directory, or absolute paths spelled differently from it (through a symbolic
  link, for example). Pass them relative to that directory instead.

- **Error messages hide more kinds of credentials.**
  If a message cannot be scanned, it is now replaced as a whole instead of being
  returned as it was. Credential headers, tokens in query strings and assignments such
  as `password=`, and more GitHub and GitLab token kinds are now covered.

  **What you must do:** nothing, unless you match on the redacted text. A header now
  keeps its name and scheme (`Authorization: Bearer [REDACTED]`), and the word after
  "token" or "password" in an ordinary sentence is no longer removed.

- **A proposal no longer repeats a credential from a remote URL.** With
  `propose: true`, `fetch()`, `pull()` and `push()` now show the remote
  without its credential. Running the operation still uses the remote as you gave it.

  **What you must do:** nothing, unless you run a proposal's `remote` argument later.
  It no longer carries the credential, so use a named remote or a git credential
  helper.

## [0.2.1] - 2026-11-03

Backport to the kit 0.4 maintenance line.

### Fixed

- **`GitRepository::log()` and `branches()` threw a `TypeError` on every non-empty
  result, on every platform, since the first release.** git ends each record with
  the separator and then a newline, and that leftover newline was parsed as a row.
  Records now split on the separator and its newline, and nothing else is trimmed,
  so a subject keeps its own trailing characters. CRLF output and a final record
  without its newline are accepted. Output that is not a record is now a
  `GitException` rather than a `TypeError`.

  **What you must do:** nothing. These calls could not succeed on a non-empty
  result before, so no working code depends on the old behaviour.

- **`status()` lost a file when a file named `0` was renamed.** The `0` was filtered
  out as if it were empty, so the next record was taken as the previous path and
  that file vanished from the result.

  **What you must do:** nothing.

### Security

- **Text in a commit can no longer forge fields or commits in `log()`.** An author
  name or a subject can contain the separators `log()` used, so a commit could shift
  its own fields or add a row with an id of its choosing. Fields are now separated
  by NUL, which a commit cannot contain.

  **What you must do:** nothing, unless you assert on the exact command through a
  custom `ProcessRunner`, in which case the `--format` argument has changed.

- **`SymfonyProcessRunner` now runs `git` by absolute path, and on Windows no
  longer goes through `cmd.exe`.** Which program ran could depend on the current
  directory, so a repository could decide what ran when a process was started
  inside it. The runner now finds `git` on `PATH` once per process, reading only
  absolute entries, and never the current directory or the repository. If it finds
  none it fails with a `GitException` (`NotFound`) rather than falling back.

  On Windows it now starts the program directly with `proc_open` instead of through
  Symfony Process, because Symfony's own `cmd.exe` and `taskkill` lookups had the
  same exposure. POSIX still uses Symfony Process.

  **What you must do:** nothing, unless one of these applies:
  - The only `git` you have is in the current directory or on a relative `PATH`
    entry. Add it to `PATH` by absolute path, or pass a `ProcessRunner` that calls
    your own copy.
  - On Windows, your first `git` on `PATH` is a `.cmd` or `.bat` wrapper. It is no
    longer run. A real `git.exe` later on `PATH` is used instead; with none, you
    get a `NotFound` error that names the wrapper.
  - You run under `open_basedir` and `git` is outside it. POSIX keeps working when
    every `PATH` entry is absolute. Otherwise you get a `NotFound` error, and need
    a `ProcessRunner` that calls `git` by absolute path.

  A custom `ProcessRunner` keeps working unchanged: it still receives the name
  `git`.

## [0.2.0] - 2026-07-31

### Added

- **`Provider\IssueProvider` — issue tracking, as an OPTIONAL capability.**
  `listIssues`, `getIssue`, `createIssue`, `updateIssue`, `commentOnIssue`, with
  a normalized issue shape (id, number, title, state, webUrl, author, labels,
  assignees, timestamps).

  **No action required, and nothing breaks.** It is deliberately a *separate*
  interface rather than five methods added to `GitProvider`: that interface is
  implemented by every provider, including ones outside this package, and adding
  to it would break each of them at load time for a capability many hosts do not
  offer. A self-hosted remote with no tracker is a perfectly good `GitProvider`.

  An adapter opts in, and a caller asks before reaching for it:

  ```php
  if ($provider instanceof IssueProvider) {
      $provider->createIssue($ref, ['title' => 'Broken']);
  }
  ```

  The normalized shape is thinner than any one host's model on purpose. GitHub
  has milestones and state reasons, GitLab has weights and epics, Bitbucket has
  kinds and priorities — none of which survive a move between hosts. What they
  all agree on is normalized; the rest belongs in `extensions`, where a consumer
  that knows its host can reach it without the contract pretending it is
  portable.

  Implemented by `particle-academy/fancy-git-github` 0.2.0. The GitLab and
  Bitbucket adapters do not implement it yet, and `instanceof` reports that
  honestly rather than throwing at call time.

[0.2.0]: https://github.com/Particle-Academy/fancy-git-php/releases/tag/v0.2.0
