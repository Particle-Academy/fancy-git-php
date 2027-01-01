# Changelog

All notable changes to `particle-academy/fancy-git` are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

> **Pre-1.0: breaking changes land in MINOR releases.** Read the entry, not the
> version number.

> **History before 0.2.0 is not recorded here.** This file starts at the release
> that introduced it; earlier versions are described by their git tags.

## [Unreleased]

## [0.5.2] - 2027-01-01

### Security

- **Hooks set in git config are now off too.** Only hook files were off by default, and
  git 2.54 and newer also take hooks from config.

  **What you must do:** upgrade. If you need such hooks, pass
  `new SymfonyProcessRunner(allowHooks: true)` for repositories you trust. If you have
  git 2.54, move to a newer git: 2.54 may not be able to switch these hooks off. A
  `ProcessRunner` of your own that uses `SymfonyProcessRunner::gitEnvironment()` gets this too; any
  other must set `hook.<event>.enabled=false` for each hook event itself.
- **`GitRepository::diff()` no longer runs a program that a submodule's config names.** It
  could do so when git was set to show submodule changes in full.

  **What you must do:** upgrade. If you set `diff.submodule` in your git config,
  `diff()` no longer uses it: a submodule always shows as its old and new commit.

### Changed

- **Docs:** `AGENTS.md` lists more of the programs a repository's config can still
  start. Nothing to do.

## [0.5.1] - 2026-12-23

### Fixed

- **The LICENSE file carries the full MIT text.** It was shortened before. The licence itself is unchanged, so there is nothing to do.
- `diff()` names a file correctly when its path contains ` b/`, such as
  `lib b/x.txt`. It used to report `x.txt b/lib b/x.txt`. Nothing to do.

## [0.5.0] - 2026-12-22

### Security

- **`GitRepository::diff()` could read files outside the repository.** When two
  refs or paths named files outside the repository, git switched to comparing
  plain files and the result (or the error) carried their contents. `diff()` now
  always compares inside the repository, keeps paths after `--`, and refuses a
  ref or path that leads outside the repository directory with
  `InvalidArgument`. **What to do:** upgrade. If you passed paths relative to a
  directory above the one you gave `GitRepository`, pass them relative to that
  directory instead.
- **Error redaction could hand back the secret it was meant to hide.** On
  hostile text in a git or server message, one redaction pattern backtracked
  until PCRE gave up, and `GitException` then kept the original message,
  credentials included. Every pattern is now linear, and if PCRE still cannot
  finish (for example under a very low `pcre.backtrack_limit`), the whole
  message becomes `GitException::UNSCANNED` instead. What is redacted on normal
  text is unchanged. **What to do:** upgrade; nothing else.
- **A proposal repeated a credential written into a remote URL.** `fetch()`,
  `pull()` and `push()` with `propose: true` put the remote, as given, into the
  proposal's `arguments` and `summary`, so `https://user:token@host/...` reached
  whatever showed, logged or forwarded the proposal. The proposal now carries the
  URL without its credential: no userinfo on an http(s) URL, no password on any
  other scheme, and known token shapes redacted. Running the operation still uses
  the remote exactly as given. **What to do:** upgrade. A proposal built from a
  credential URL no longer replays with that credential; use a named remote or a
  git credential helper instead of a credential in the URL.
- **BREAKING: hooks no longer run by default. A repository could make the
  package run programs it names in its own config.** Hooks (for example `post-checkout`, `pre-push`), `core.fsmonitor`
  during `status()`, a diff `textconv` driver during `diff()`, and
  `gpg.program` through `log.showSignature` during `log()` all ran, so opening an
  untrusted repository was enough to run them. `SymfonyProcessRunner` now turns these off for
  every command, through `GIT_CONFIG_*` variables that outrank the repository's
  config: hooks off, `core.fsmonitor=false`, `log.showSignature=false`, and the
  `fd::` transport refused next to `ext::`. git no longer prompts for a password.
  `diff()` also passes `--no-textconv`. Needs git 2.31 or newer. **What to do:**
  upgrade. If you rely on hooks, pass
  `new SymfonyProcessRunner(allowHooks: true)` for repositories you trust; with
  Git LFS you need this, or `push()` does not upload the LFS files. A
  `ProcessRunner` of your own does not get these settings; add them yourself
  (see `SymfonyProcessRunner::gitEnvironment()`). **Still not covered:** content
  filters (which `status()` and `diff()` also run), `core.sshCommand`, credential helpers and a remote's
  `uploadpack` / `receivepack`. `AGENTS.md` lists which methods run them.

### Fixed

- Preserve the third-party checker exit code through checkout cleanup on Windows CI; a failed check can no longer report success.

### Changed

- Rebranded the display name to Fancy Dev Kit (README and package description). Package names, the npm scope, URLs and the `fancy-ui` MCP id are unchanged.
- **Docs:** `AGENTS.md` added: the guide to using this package (install, its entries on the Fancy MCP catalog server, API essentials, traps). `CONTRIBUTING.md` added for the contributor notes, with `CLAUDE.md` as a symlink to it. The README points to the MCP server and to `AGENTS.md`. No code changed; nothing to do.
- CI: re-pin org third-party allowlist to 2614224
- Tests moved to Pest (`^5.0`); `phpunit/phpunit` removed from require-dev (Pest brings it transitively). No runtime change.
- Tests: the control in `PlantedGitTest` "a planted cmd exe does not run" now uses a deliberately vulnerable runner the suite owns (`proc_open` with a bare `cmd` and no shell), instead of borrowing `symfony/process`'s wrapper. From 8.1.10 Symfony resolves `cmd.exe` by full path, so the borrowed control stopped firing (measured: exit 0, not the plant's 7) and could no longer prove the test detects a vulnerable runner. The library-safety assertions are unchanged. With that settled, the lockfile moves to Pest 5.3.7 (`symfony/process` 8.1.10, `phpunit/phpunit` 13.4.7). No runtime change; nothing to do.

## [0.4.1] - 2026-11-03

### Fixed

- **`GitRepository::log()` and `branches()` threw a `TypeError` on every non-empty
  result, on every platform, since the first release.** git ends each record with
  the separator and then a newline, and that leftover newline was parsed as a row.
  Records now split on the separator and its newline, and nothing else is trimmed,
  so a subject keeps its own trailing characters. CRLF output and a final record
  without its newline are accepted. Output that is not a record is now a
  `GitException` rather than a `TypeError`. The `git-log` and `git-branches` flow
  nodes call these methods and failed the same way, so they work once this version
  is installed.

  **What you must do:** nothing. These calls could not succeed on a non-empty
  result before, so no working code depends on the old behaviour.

- **Text in a commit can no longer forge fields or commits in `log()`.** An author
  name or a subject can contain the separators `log()` used, so a commit could shift
  its own fields or add a row with an id of its choosing. Fields are now separated
  by NUL, which a commit cannot contain.

  **What you must do:** nothing, unless you assert on the exact command through a
  custom `ProcessRunner`, in which case the `--format` argument has changed.

- **`status()` lost a file when a file named `0` was renamed.** The `0` was filtered
  out as if it were empty, so the next record was taken as the previous path and
  that file vanished from the result.

  **What you must do:** nothing.

## [0.4.0] - 2026-11-03

### Changed

- **The tag workflow is now `.github/workflows/publish.yml`, named `Publish`**
  (it was `release-gate.yml`, "Release gate"). Every Particle-Academy package
  publishes from that file under that name. What it does is unchanged: on a
  `v*` tag it checks that `CHANGELOG.md` has an entry for the version and that
  the entry is the newest one. Packagist syncs from the tag and never reads the
  workflow file, so nothing about how a release reaches Composer changes.

  **What you must do:** nothing. Only a script that looks runs up by the old
  file (`gh run list --workflow=release-gate.yml`) needs `publish.yml` instead.

### Security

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

## [0.3.1] — 2026-09-13

### Fixed

- **Error-message redaction no longer blanks ordinary provider text.** It removed
  the word after any "token", "password" or "Bearer", so GitLab's
  "Token scope insufficient" reached you as "[REDACTED] insufficient", and
  "use a token instead of a password" lost half its words. Redaction now matches
  credentials by their shape or their context instead.

  **What you must do:** nothing, unless you matched on the old output. A redacted
  header now keeps its name and scheme — `Authorization: Bearer [REDACTED]`
  rather than `Authorization: [REDACTED]` — so a test asserting the old string
  needs the new one.

### Security

- **Redaction now catches secrets it used to let through:** a `PRIVATE-TOKEN:`,
  `JOB-TOKEN:` or `DEPLOY-TOKEN:` header whose value has no `glpat-` prefix,
  `Authorization: Basic …`, credentials in a query string or assignment
  (`private_token=`, `access_token=`, `password=`, `client_secret=`), GitHub
  fine-grained PATs (`github_pat_…`), and GitLab's other token kinds (`glcbt-`,
  `gldt-`, `gloas-`, `glrt-`, `glptt-`, `glft-` and the rest). Classic GitHub
  tokens, `glpat-`, bearer values and URL userinfo are still caught.

  **What you must do:** nothing. The cases are pinned in
  `tests/fixtures/redaction-cases.json`, shared byte-for-byte with
  `@particle-academy/fancy-git` 0.3.1 so the PHP and Node runtimes redact
  identically.

## [0.3.0] — 2026-08-07

### Changed

- **BREAKING — PHP 8.3 is no longer supported.** `require.php` moves from `^8.3` to `^8.4`.

  **What you must do:** on PHP 8.4 or newer, nothing. On 8.3, either upgrade PHP first or stay on the previous release — it keeps working and is unaffected by this.

- CI now tests PHP 8.4 only, instead of a matrix spanning versions this package no longer claims to support. A matrix that tests what the manifest forbids is worse than none — it reports green for a combination nobody can install.

### Why

These are the kit 0.5 platform floors. The suite was split across PHP 8.2 and 8.3 with the framework spanning 11–13, so no package could rely on anything newer than its weakest sibling. Every PHP package in the kit takes the same floors at once, so a consumer never has to resolve a mix.

Pre-1.0, so this lands in a MINOR. **No API changed, nothing was removed, nothing was renamed** — only what the package requires.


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
