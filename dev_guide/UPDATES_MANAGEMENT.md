# Updates (Portal Self-Update) — Implementation Guide

> **Reference implementation:** Miso `miso_web`, Dakoii portal, `/dakoii/updates`.
> The core logic is `app/Services/SelfUpdateService.php`; the HTTP layer is
> `app/Controllers/Dakoii/Updates.php`.
>
> **Documented:** 2026-11-04 against that implementation.
>
> This document describes the feature as built, and is written so the same
> feature can be rebuilt in a different application. File names and class names
> in §5 and §12 come from the reference implementation; §13 maps the design to
> other frameworks and languages. Where a detail is specific to Miso, it is
> marked as such.

---

## Contents

1. [What the feature is](#1-what-the-feature-is)
2. [Why it is built this way](#2-why-it-is-built-this-way)
3. [Request lifecycle](#3-request-lifecycle)
4. [Prerequisites](#4-prerequisites)
5. [Reference implementation map](#5-reference-implementation-map)
6. [Configuration, state, and storage](#6-configuration-state-and-storage)
7. [Core service contract](#7-core-service-contract)
8. [HTTP layer](#8-http-layer)
9. [User interface](#9-user-interface)
10. [Security model](#10-security-model)
11. [Implementation plan for a new app](#11-implementation-plan-for-a-new-app)
12. [Code skeletons](#12-code-skeletons)
13. [Porting to another stack](#13-porting-to-another-stack)
14. [Server and repository setup](#14-server-and-repository-setup)
15. [Operator runbook](#15-operator-runbook)
16. [Testing](#16-testing)
17. [Troubleshooting](#17-troubleshooting)
18. [Known limitations and sensible extensions](#18-known-limitations-and-sensible-extensions)
19. [Acceptance checklist](#19-acceptance-checklist)
20. [Glossary](#20-glossary)

Appendices: [A — Result contracts](#appendix-a--result-contracts) ·
[B — Minimum file checklist](#appendix-b--minimum-file-checklist-for-a-new-app) ·
[C — Should you build this?](#appendix-c--quick-decision-table-should-you-build-this)

### How to use this guide

- **Deciding whether to build it:** §1, §2, and Appendix C.
- **Understanding the behavior:** §3 and §7; these are the contract.
- **Planning the work:** §4, §6, and §11.
- **Writing the code:** §5 for the reference map, §8–§10 for HTTP/UI/security,
  and §12 for skeletons.
- **Porting to another framework:** §13.
- **Deploying and running it:** §14 and §15.
- **Verifying it:** §16 and §19.

---

## 1. What the feature is

The Updates feature is a **pull-based self-update mechanism controlled from an
administrative web page**. It lets a trusted operator:

- See which commit and branch the installed application is running.
- See which Git remote it follows and whether tracked files have local edits.
- Ask the server to fetch the remote and report how many commits it is behind,
  including the subject of the newest remote commit.
- Apply the new commits with a **fast-forward-only** pull.
- Choose which remote branch updates follow.
- Save, replace, or remove the Git credential used for a private HTTPS remote.
- Review recent update attempts, with their result and message.

The feature is deliberately not a deployment pipeline. It is a small, guarded
operation for a conventional server that already runs the application from a Git
working tree.

### 1.1 Typical use case

A PHP application is deployed by cloning its repository onto a server. The
operator fixes a bug locally, pushes to `main`, opens the admin page, clicks
**Check for updates**, sees "2 new commit(s) available", types `UPDATE`, and
clicks **Update now**. The server:

1. Re-checks the remote.
2. Refuses if the working tree is not clean or is on the wrong branch.
3. Backs up the database.
4. Preserves the production `.env`.
5. Runs `git pull --ff-only`.
6. Restores the production `.env`.
7. Runs pending database migrations.
8. Writes an audit row and reports the old and new commit.

### 1.2 Capabilities

| Capability | HTTP surface | Network call |
|---|---|---|
| Show installed state | `GET /updates` | None (local Git commands only) |
| Check remote | `POST /updates/check` | `git fetch` + local comparison |
| Apply update | `POST /updates/apply` | `git pull --ff-only`, then migrations |
| Save credential | `POST /updates/credential` | None; validated by the next check |
| Remove credential | `POST /updates/credential/delete` | None |
| Choose branch | `POST /updates/branch` | None |
| Load branch list | `POST /updates/branches` | `git ls-remote --heads` |
| Review history | Part of `GET /updates` | None (database) |

Paths in this table are relative to the application's admin prefix. In the
reference, the base URL is `/miso` and the full page is
`/miso/dakoii/updates`; a new app can mount the same routes under `/admin` or
another protected prefix.

### 1.3 Non-goals

This feature does **not**:

- Install Composer/npm dependencies or build front-end assets after a pull.
- Roll back code automatically when migrations fail.
- Provide zero-downtime deployment, maintenance mode, or a load-balancer
  hand-over.
- Coordinate multiple application servers. Each server would update itself
  independently, which is usually the wrong model.
- Accept webhooks, schedule updates, or update without an operator.
- Verify commit signatures or release tags.
- Replace a CI/CD pipeline for immutable containers or artifact deployments.
- Protect against a compromised administrator account or a compromised
  upstream repository. It reduces accident risk, not supply-chain risk.

---

## 2. Why it is built this way

The feature executes privileged Git and database commands from a browser
request. Every design decision follows from that.

### 2.1 Threat and failure model

| Risk | Consequence | Control in the reference implementation |
|---|---|---|
| Command injection through request data | Arbitrary server command execution | Git is invoked with an **argument array** and no shell. The only request-derived value on a command line is a branch name, and it is validated first. Credentials are written to a separate file and referenced by path. Remote and binary come from config, never from the request. |
| Force-push or divergent history overwrites local work | Lost commits or broken install | `git pull --ff-only`. A non-fast-forward pull fails and changes nothing. |
| Local edits are overwritten | Lost hotfixes or server changes | The update is refused when tracked files have local changes. Untracked files are ignored. |
| Production configuration is replaced by the repository | Wrong database, debug mode, broken mail | `.env` is snapshotted before the pull and restored after it. |
| Bad release breaks the schema | Application unusable | A database backup is taken before the pull, and migrations run afterwards. A failed backup cancels the update before anything changes. |
| Two operators update at once | Interleaved pulls, double migrations | A non-blocking `flock` lock allows one update at a time. |
| CSRF or a stray click | Unintended deployment | Authenticated route group, global CSRF filter, typed confirmation phrase, per-account rate limit. |
| Stolen Git token | Repository read (or write, if over-scoped) | Token stored `0600`, outside the repository and the database; strongly recommended to be read-only. |
| Secret leaks into the page | Credential disclosure | Saved token is never rendered back. Remote URL is displayed with userinfo redacted. |
| Credential reaches a database backup | Credential disclosure | Credential lives in a file under `writable/`, not in the database. |
| Git waits for a password and the request hangs | Worker exhaustion | `GIT_TERMINAL_PROMPT=0`; every git command has a 60-second timeout. |
| SSH waits for a passphrase or host-key answer | Worker exhaustion | `GIT_SSH_COMMAND` uses `BatchMode=yes` and `StrictHostKeyChecking=accept-new`. |
| Audit trail is lost or an audit failure breaks deployment | No accountability, or update fails for a logging reason | Audit writes are wrapped so they never throw; failures are logged instead. |
| Temporary file is half-written | Corrupt settings or credential | Settings and credentials are written to a temporary file and atomically renamed. |

### 2.2 Design rules

Treat these as requirements when porting:

1. **The server decides, not the browser.** The page may hide or warn, but every
   refusal condition is re-checked server-side inside the apply action.
2. **No request data in a shell.** Use an executable plus an argument list.
3. **Fast-forward only.** Never `git reset --hard`, `git pull --rebase`, or
   `git clean` as part of an update.
4. **Backup before mutation.** If the backup fails, do not touch the working
   tree.
5. **Preserve production configuration.** Snapshot it, not just "hope it is
   untracked".
6. **One update at a time.** Use an OS-level lock, not a database flag alone.
7. **Fail closed, explain clearly.** A refusal must say what is wrong and what
   the operator should do.
8. **Audit every apply attempt**, including refusals caused by a bad
   confirmation phrase and failures.
9. **Keep secrets out of the repository, the database, and the page.**
10. **Do the minimum.** Pull code and run migrations. Do not silently run
    arbitrary post-deploy scripts.

### 2.3 Why the update is manual

An automatic pull on page load or a cron every minute makes failures harder to
attribute and can deploy a broken commit while nobody is watching. The manual
trigger creates an operator, a timestamp, an audit row, and a clear moment to
verify the application. This is a deliberate product decision worth keeping
when porting.

---

## 3. Request lifecycle

### 3.1 Page load — `GET /updates`

```
Browser
  │
  ▼
Auth filter (portal session)
  │
  ▼
Updates::index
  ├── SelfUpdateService::status(false)
  │     ├── git rev-parse --short HEAD
  │     ├── detect branch (three fallbacks)
  │     ├── git status --porcelain --untracked-files=no
  │     └── git remote get-url <remote>   (redacted for display)
  ├── GitCredentialService::read()        (username + saved date only)
  ├── UpdateSettingsService::branch()     (chosen branch or config default)
  ├── UpdateSettingsService::branches()   (last loaded list)
  └── MigrationAuditModel::recent(200)    (filter action = self_update)
  │
  ▼
HTML page
```

The page load performs **no network call**. Git commands are local and cheap.
This keeps the admin page responsive on a server with a slow or unreachable
remote, and it means opening the page cannot accidentally trigger a fetch.

### 3.2 Check — `POST /updates/check`

```
CSRF filter → portal auth filter → Updates::check
  │
  ▼
SelfUpdateService::status(true)
  ├── all local state from §3.1
  ├── git fetch --quiet <remote> <branch>
  ├── git rev-parse --short <remote>/<branch>
  ├── git rev-list --count HEAD..<remote>/<branch>
  └── git log -1 --format=%s <remote>/<branch>
  │
  ▼
Flash notice ("N new commit(s) available" or "up to date")
or flash error ("Could not check for updates: …")
  │
  ▼
Redirect back to GET /updates
```

`fetch` updates remote-tracking refs but not the working tree. It is safe to
run repeatedly. A check is **not** written to the audit table in the reference
implementation; only apply attempts are (branch and credential changes have
their own audit actions).

### 3.3 Apply — `POST /updates/apply`

```
CSRF filter → portal auth filter → Updates::apply
  ├── rate limit: 3 per portal account per minute
  ├── compare confirm field with "UPDATE" using hash_equals
  ├── audit refusal if the phrase does not match
  ▼
SelfUpdateService::apply()
  ├── acquire writable/cache/self-update.lock (LOCK_EX | LOCK_NB)
  ├── status(true)                     ← re-check remote while locked
  ├── refuse on: Git error, detached HEAD, wrong branch, dirty tree
  ├── if not behind: return "Already up to date."
  ├── DbBackupService::backup()        ← fail here means nothing changed
  ├── snapshot .env to writable/cache/self-update/.env
  ├── reset tracked .env to HEAD (so it cannot block the pull)
  ├── git pull --ff-only <remote> <branch>
  │     └── on failure: restore .env, return failure + backup name
  ├── restore .env (write it back if the pull changed it)
  ├── git rev-parse --short HEAD       ← new commit
  └── MigrationRunner::migrate()
        └── failure does not undo the code update; reported as partial success
  │
  ▼
Audit row (action = self_update, version = new commit, result = success|error)
  │
  ▼
Flash notice or error, redirect to GET /updates
```

### 3.4 Refusal order

The order matters. It produces the most useful message and avoids unnecessary
work:

| # | Condition | Result |
|---|---|---|
| 1 | Lock cannot be taken | "Another update is already running. Wait for it to finish." |
| 2 | Any Git error while reading local state or fetching | "Update refused: The local Git repository could not be read: …" or "Update refused: The remote could not be reached: …" |
| 3 | Detached HEAD | "Update refused: this install is not on a branch (detached HEAD). Check out `<branch>` first." |
| 4 | Current branch ≠ configured branch | "Update refused: this install is on branch `x`, not `y`." |
| 5 | Tracked files have local edits (except preserved files) | "Update refused: tracked files have local changes on the server. Commit or discard them first, then try again." |
| 6 | Already up to date | Success: "Already up to date." No backup, no pull, no migrations. |
| 7 | Backup fails | "Could not create a database backup, so nothing was changed: …" |
| 8 | Pull fails | "The pull failed and the code was not changed: …" (the service result also carries the backup name; the reference page does not display it) |
| 9 | Migrations fail after a successful pull | Code is updated, but overall result is failure: "Code updated to `<commit>`, but migrations failed: …" |

---

## 4. Prerequisites

### 4.1 Required

| Requirement | Why it is required | How to verify |
|---|---|---|
| The application directory is a **Git working tree** | The feature pulls into it | `git -C /path/to/app rev-parse --is-inside-work-tree` prints `true` |
| The checkout has a remote and a branch | There must be something to follow | `git remote -v`, `git branch --show-current` |
| The web-server user can execute Git | The PHP process runs Git | `sudo -u www-data git --version` (use the real web user) |
| `proc_open` is enabled (PHP) | Git is a child process | `php -r "var_dump(function_exists('proc_open'));"` |
| The web-server user can **write** the working tree | A pull changes files | Create and delete a file in the app root as that user |
| Outbound HTTPS or SSH to the Git host | Fetch and pull | `sudo -u www-data git fetch origin` |
| A database backup mechanism | Safety before schema changes | Run a backup and restore it on a scratch database |
| A non-interactive migration runner | Schema changes after code | `php spark migrate` or the app's equivalent works without prompts |
| An authenticated administrator area | Only trusted operators may update | Portal/admin filter exists |
| CSRF protection on POST | Prevents cross-site update triggers | Framework CSRF filter enabled |
| HTTPS on the admin page | Protects session and typed token | Valid certificate |

### 4.2 Recommended

- A read-only SSH deploy key scoped to one repository.
- A staging server that follows the same branch, so a bad commit is seen before
  production.
- A monitoring check after deployment (HTTP 200 on a health endpoint).
- `opcache.validate_timestamps` enabled, or an explicit PHP-FPM reload after an
  update. A pull changes files, but a worker with a stale opcode cache can keep
  serving old code.
- File and database backups retained outside the application directory.
- A maintenance window or maintenance-mode toggle for updates that include
  migrations. The reference implementation does not add one.

### 4.3 Deployment models

| Deployment model | Compatible? | Notes |
|---|---|---|
| Git checkout on the server | Yes, directly | The intended model. |
| Files copied by FTP/rsync | No | There is no remote to pull from. Do not add this page. |
| Immutable container image | No, by design | Build and deploy a new image instead. A page that mutates a running container is an anti-pattern. |
| Multiple app servers behind a load balancer | Not as-is | Each server would need its own page and coordinate with the others. Prefer a deployment pipeline. |
| Serverless / managed platform | No | No persistent working tree and often no outbound Git. |
| App in a subdirectory of a monorepo | Not as-is | `git pull` affects the whole repository, and `git status` paths are relative to the repository root. Use a dedicated deploy repository or adjust every path consistently. |

If the application is not a Git checkout, stop here. A different feature —
artifact deployment or a release channel — is the correct design.

### 4.4 Permissions summary

The web-server user needs:

- Read access to the whole application.
- Write access to `.git/` and the files a pull may replace.
- Write access to the directory holding update settings and credentials
  (`writable/` in the reference), mode `0700` for the credential directory.
- Write access to the backup directory.
- Permission to run `git`, `mysqldump`, and `php` (or the equivalent migration
  command).

It does **not** need `sudo`, a shell, or write access to the remote. A read-only
deploy key is sufficient.

---

## 5. Reference implementation map

| File | Responsibility |
|---|---|
| `app/Services/SelfUpdateService.php` | Core engine: status, branch list, refusal gates, backup, `.env` preservation, `git pull --ff-only`, migrations, lock. |
| `app/Services/UpdateSettingsService.php` | Branch choice and last-loaded remote branch list, stored in `writable/update-settings.json`. Atomic writes and branch-name validation. |
| `app/Services/GitCredentialService.php` | GitHub username + token stored in `writable/credentials/git-https` as a git `store` helper file. Validation, `0600` permissions, redacted read-back. |
| `app/Services/DbBackupService.php` | Database dump before an update. `mysqldump` with a pure-PHP fallback, `.part` file, retention. |
| `app/Libraries/MigrationRunner.php` | Runs pending migrations as one batch under an advisory lock. |
| `app/Models/MigrationAuditModel.php` | Append-only audit rows. Failures never break the action being recorded. |
| `app/Controllers/Dakoii/Updates.php` | HTTP endpoints, authorization at the route layer, throttling, confirmation phrase, flash messages, auditing. |
| `app/Filters/DakoiiFilter.php` | Portal authentication and idle-session gate applied to the route group. |
| `app/Config/Routes.php` | Routes under the protected `dakoii` group. |
| `app/Config/Miso.php` | `gitBinary`, `updateRemote`, `updateBranch`, `backupRetention`, `backupMysqldumpPath`. |
| `app/Config/Services.php` | Shared instances `gitCredentials` and `updateSettings` (test injection points). |
| `app/Views/dakoii/updates/index.php` | Page: install state, apply form, credential panel, branch panel, history. |
| `app/Views/dakoii/layout.php` | Adds the **Updates** navigation item. |
| `app/Database/Migrations/2026-11-02-120041_CreateMigrationAudit.php` | Creates `migration_audit`. |
| `.gitignore` | Ignores backups, credentials, and update settings. |
| `tests/unit/SelfUpdateServiceTest.php` | Unit tests with a fake Git runner. |
| `tests/unit/UpdateSettingsServiceTest.php` | Settings and branch validation. |
| `tests/feature/DakoiiUpdatesTest.php` | Page, credential, branch, and auth behavior. |

---

## 6. Configuration, state, and storage

### 6.1 Configuration

The reference uses three settings in `Config\Miso`, all overridable from `.env`
with the `miso.` prefix:

| Key | Default | Meaning |
|---|---|---|
| `miso.gitBinary` | `git` | Git executable. Use an absolute path when the web user's `PATH` does not include Git. |
| `miso.updateRemote` | `origin` | Remote name to fetch and pull from. Never taken from the request. |
| `miso.updateBranch` | `main` | Default branch until the operator chooses one on the page. |

```dotenv
miso.gitBinary = /usr/bin/git
miso.updateRemote = origin
miso.updateBranch = main
```

Related backup settings:

| Key | Default | Meaning |
|---|---|---|
| `miso.backupRetention` | `10` | Number of database dumps to keep. `0` keeps everything. |
| `BACKUP_MYSQLDUMP_PATH` | `mysqldump` | Absolute path to `mysqldump` when it is not on `PATH`. If the binary is unavailable or fails, the service automatically falls back to the PHP dumper. |

**Porting note:** do not let the request choose the remote, the branch, or the
binary. The branch may be *selected* from a list, but the value must be
validated against Git's branch-name rules and then passed as a separate
argument.

### 6.2 Update settings — `writable/update-settings.json`

The chosen branch and the last branch list are stored as JSON outside the
database, so they survive a redeploy without a migration and cannot be lost by
restoring an older database dump.

```json
{
    "branch": "develop",
    "branches": [
        "develop",
        "main",
        "release/1.2"
    ],
    "loadedAt": "2026-11-04 10:30"
}
```

Rules:

- Missing, unreadable, or corrupt JSON falls back to the configured default
  branch and an empty list. It never breaks the page.
- An invalid stored branch is ignored and the configured default is used.
- `branches` is filtered through the same validation, de-duplicated, and sorted.
- `loadedAt` is stored as metadata but is not currently displayed by the reference page.
- Writes go to `<file>.tmp`, then `rename()`. A crash cannot leave a
  half-written JSON document.
- The file is not secret; permissions follow the server umask.

### 6.3 Git credential — `writable/credentials/git-https`

Only needed for a private HTTPS remote when no SSH key or system credential
helper is configured.

Format (exactly what Git's `store` helper reads):

```
https://<username>:<token>@github.com
```

Validation:

- Username: 1–39 characters, letters/digits/hyphens, must start with a letter
  or digit.
- Token: 20–255 characters from `[A-Za-z0-9_]`. The UI hints that it starts
  with `github_pat_` or `ghp_`, but the regex is the actual gate.
- The format is checked locally; only the next **Check for updates** proves the
  credential works.

Rules:

- Directory mode `0700`; file mode `0600`.
- Created with the restrictive mode **before** the secret is written.
- Written to a temporary file and renamed.
- Never stored in the database, the repository, `.env`, or a URL.
- The page only ever reads back the username and file modification time. The
  token is never returned to the browser.
- Removing it deletes the file; Git then falls back to SSH, a system credential
  helper, or no authentication.
- Git is invoked with `-c credential.helper=` followed by
  `-c credential.helper=store --file=<path>`. The empty value clears any
  inherited helper so the saved credential is the one that is used.

**Porting note:** if your framework has an encrypted secret store, prefer it.
The file store is used here specifically so the token never enters a database
backup copied off the server. Whatever you choose, keep it outside the
repository and outside database dumps.

**Host note:** the credential service is written for `github.com` (the file
format and the host constant). The Git commands themselves work with any HTTPS
or SSH remote. For GitLab, Bitbucket, or a self-hosted server, parameterize the
host and adapt the username/token validation and UI labels. A deploy key is
usually simpler than a token on those hosts too.

### 6.4 Audit table — `migration_audit`

The reference reuses the audit table created for the migration console. In a new
application, either reuse an existing append-only audit table or create a
dedicated `deployment_audit`. The migration console, audit model, backup service,
and migration runner are documented in `MIGRATION_MANAGEMENT.md`.

| Column | Type | Meaning in this feature |
|---|---|---|
| `id` | `CHAR(26)` ULID | Primary key. |
| `user_id` | `CHAR(26)` nullable | Portal account that acted. `NULL` if the account was deleted. |
| `action` | `VARCHAR(32)` | `self_update`, `update_branch`, or `git_credential`. |
| `version` | `VARCHAR(255)` nullable | New commit hash for `self_update`; unused otherwise. |
| `class` | `VARCHAR(255)` nullable | Unused by this feature. |
| `batch` | `INT` nullable | Unused by this feature. |
| `result` | `ENUM('success','error')` | Outcome of the attempt. |
| `message` | `TEXT` nullable | Human-readable detail, truncated to 2000 characters by the controller. |
| `created_at` | `DATETIME` | When the action happened. |

Indexes: `created_at`, `version`, `user_id`. The reference adds a foreign key
from `user_id` to the portal users table with `ON DELETE SET NULL`.

Reference behavior:

- `record()` catches every exception and writes to the application log. An audit
  problem must never take down the action it is recording.
- `recent(200)` returns the newest rows, newest first.
- The Updates page filters that list to `action = self_update`, so the history
  panel shows update attempts only.
- A check is not audited. Apply attempts, branch changes, and credential
  changes are. Rate-limit and CSRF rejections never reach the controller and
  are not audited.

**Porting recommendation:** if you create a dedicated table, use explicit
columns such as `from_commit`, `to_commit`, `backup_file`, and
`migrations_result`. Do not overload `version`/`class`/`batch` as the reference
does; that is a reuse shortcut, not a model to copy.

### 6.5 Transient files

| Path | Purpose | Lifetime |
|---|---|---|
| `writable/cache/self-update.lock` | `flock` serialization | Persistent empty file; lock is released when the request ends |
| `writable/cache/self-update/.env` | Snapshot of production config during a pull | Deleted after restore |
| `writable/backups/<db>-backup-YYYY-MM-DD_HHMMSS.sql` | Pre-update database dump | Retention-pruned |
| `writable/update-settings.json` | Chosen branch and branch list | Persistent |
| `writable/credentials/git-https` | Git HTTPS credential | Persistent until removed |

### 6.6 Ignore rules

Add these to `.gitignore` so production state never enters the repository:

```gitignore
/writable/backups/*
!/writable/backups/index.html
/writable/credentials/*
!/writable/credentials/index.html
!/writable/credentials/.htaccess
/writable/update-settings.json
```

Also deny direct web access to `writable/` at the web-server level. The
credential file must not be fetchable even if the web root is misconfigured.

### 6.7 What is intentionally not in the database

- The chosen branch: it must survive a database restore and needs no schema
  migration.
- The Git token: it must not be included in a database dump.
- The password for the Git host: never stored; use a deploy key or token.

---

## 7. Core service contract

`SelfUpdateService` is the only component that runs Git. The controller never
builds a Git command. This separation is important: it makes the refusals
testable without a repository and keeps HTTP concerns out of the update logic.

### 7.1 Construction and environment

The constructor accepts optional config, a callable Git runner, a credential
service, and a settings service. The defaults are the real implementations. The
callable is the seam used by unit tests to simulate a missing Git, a detached
HEAD, a dirty tree, or an unreachable remote.

Before any command, set:

| Variable | Value | Reason |
|---|---|---|
| `GIT_TERMINAL_PROMPT` | `0` | A missing HTTPS credential fails immediately instead of hanging forever. |
| `GIT_SSH_COMMAND` | `ssh -o BatchMode=yes -o StrictHostKeyChecking=accept-new` | No passphrase or host-key prompt. A new host key is accepted once; a changed one is still refused. Only set if not already configured. |
| `HOME` | web user's home, when missing | Git finds `~/.ssh` and `~/.gitconfig`. Set via `posix_getpwuid(posix_geteuid())` when available. |

**Never** unset `GIT_ASKPASS` blindly or set `SSH_ASKPASS` without thought; the
goal is "fail fast", not "find another way to prompt".

### 7.2 `status(bool $fetch = true)`

Returns a single array. Every page and every apply decision reads this shape.

| Key | Type | Meaning |
|---|---|---|
| `available` | `bool` | `true` when the remote branch is ahead of `HEAD`. |
| `branch` | `string` | Current local branch, or `''` when detached/unknown. |
| `expectedBranch` | `string` | Branch updates follow (settings override or config default). |
| `branchMatches` | `bool` | Current branch equals `expectedBranch` and is not detached. |
| `detached` | `bool` | `HEAD` is not on a branch. |
| `commit` | `string` | Short local commit. |
| `remoteCommit` | `string` | Short remote commit; empty when not fetched. |
| `remoteUrl` | `string` | Remote URL with userinfo redacted; empty if unavailable. |
| `behind` | `int` | `git rev-list --count HEAD..<remote>/<branch>`. |
| `dirty` | `bool` | A tracked, non-preserved file has local changes. |
| `latestSubject` | `string` | Subject line of the newest remote commit. |
| `error` | `?string` | A human-readable problem, or `null`. |

Behavior details:

1. **Local state first.** Read `HEAD`, detect the branch, check for local
   changes, read the remote URL. If Git fails here, set:
   `The local Git repository could not be read: <message>` and return
   immediately. Never report a Git failure as "branch is empty".
2. **Fetch only when asked.** `status(false)` makes no network call and leaves
   `available = false`, `behind = 0`.
3. **Remote failure is separate.** If fetch or comparison fails, keep the local
   fields and set:
   `The remote could not be reached: <message><remedy>`.
   The page can still show the local commit and branch.
4. **Remedies.** For known Git errors, append an actionable sentence:
   - authentication/username/password → check the saved credential or add an
     SSH deploy key;
   - `Permission denied (publickey)` → add the public key as a read-only deploy
     key and check which user runs the web server;
   - `Host key verification failed` → add the host key to the web user's
     `known_hosts`;
   - `terminal prompts disabled` → configure authentication without a prompt.

A fetch failure must not be silently treated as "up to date".

### 7.3 `remoteBranches()`

Runs:

```
git ls-remote --heads <remote>
```

Parses lines of the form `<sha>\trefs/heads/<name>`, keeps `<name>`, sorts, and
returns a list. On failure, throw with the same remedy text used by `status()`.
An empty list means the remote answered but published no branches; the
controller treats that as an error and does not overwrite the saved list.

### 7.4 `apply()`

The public method acquires the lock, delegates to a private `doApply()`, and
always releases the lock in `finally`.

Return shape:

```php
[
    'success'    => bool,
    'message'    => string,
    'from'       => string,   // optional, old short commit
    'to'         => string,   // optional, new short commit
    'backup'     => string,   // optional, backup file name
    'migrations' => array,    // optional, raw MigrationRunner result
]
```

Success and failure are values, not exceptions. Expected refusals (wrong branch,
dirty tree, backup failure, pull failure) return `success = false` and a
message. Unexpected exceptions are caught by the controller and turned into a
generic error plus a log entry.

### 7.5 `commandFor()` and process execution

`commandFor($args)` returns the full argument list:

```php
[gitBinary, ...credentialHelperArgs, ...$args]
```

Execution rules:

1. Use `proc_open()` with an **array command**, not a shell string. On Windows,
   an array command avoids `cmd.exe` entirely.
2. Set the working directory to the application root, not the PHP process's
   incidental current directory.
3. Open `stdin`, `stdout`, and `stderr` pipes. Close `stdin` immediately.
4. Poll with a 60-second deadline per Git command. Kill the process on timeout
   and throw `git <subcommand> timed out after 60 seconds.`
5. Read stdout/stderr non-blocking to avoid a full pipe buffer deadlocking the
   child.
6. Read the exit code from `proc_get_status()`. Do **not** rely on
   `proc_close()` after reading the status: on Linux it returns `-1` once the
   status has been consumed.
7. A process killed by a signal is treated as `128 + signal`.
8. If the exit code cannot be determined, treat non-empty stderr as failure.
9. On failure, throw with the first 500 characters of stderr; never include the
   full environment or command line in the user-facing message.

**Why the exit-code detail matters:** a naive implementation that uses
`proc_close()` as the exit code will report every command that runs longer than
one poll as failed on Linux. This is a real bug the reference test suite guards
against.

### 7.6 Branch detection

Try three commands in order, so old Git versions and repositories without
commits still work:

1. `git branch --show-current` — Git ≥ 2.22, prints nothing on detached HEAD.
2. `git symbolic-ref --short HEAD` — older Git, or a branch with no commits.
3. `git rev-parse --abbrev-ref HEAD` — last resort; `HEAD` means detached.

Return `''` when detached or unreadable. The caller sets `detached = true`.

### 7.7 Dirty-tree detection

Run:

```
git status --porcelain --untracked-files=no
```

Then:

- Ignore empty lines.
- Strip the two-character status prefix (`XY `), and split renames on ` -> `.
- Treat a path as **preserved** when it is `.env` or ends with `/.env`.
- If any other path remains, the tree is dirty.
- Untracked files never block an update. Production servers legitimately keep
  uploads, logs, and `.env` outside version control.
- `Preserved` files are excluded from the dirty check because the service
  snapshots them and resets tracked copies before pulling.

Extend `PRESERVED_FILES` for any other production-only tracked file the new
application has (for example a generated config file). Do not extend it to
application code: local code edits should block an update.

### 7.8 Preserving production configuration

The reference preserves `.env`:

1. Read the file into memory if it exists.
2. Write a copy to `writable/cache/self-update/.env`.
3. Before pulling, if the file is tracked, run `git checkout -- .env` so a
   local edit cannot stop the fast-forward.
4. Pull.
5. After the pull, compare the current file with the snapshot. If it differs
   (or is missing), write the snapshot back.
6. Delete the snapshot.

Failure handling: if the pull fails, restore the snapshot before returning.
Preservation failures are intentionally non-fatal and silent in the
reference: a pull should not fail because a cache directory could not be
created. In a stricter port, log the failure or fail closed instead, because a
silent preservation failure can leave production configuration changed.

**Porting note:** if configuration lives in a file outside the repository,
nothing needs preserving. If it is tracked, either stop tracking it or use this
snapshot approach. Never let `git pull` decide production configuration.

**Path assumption:** the reference assumes the application root is the Git
working-tree root. If the app lives in a subdirectory of a larger repository,
`git status` paths are relative to the repository root while the file is read
from the application root. Adjust both paths consistently, or use a dedicated
deploy repository.

**Operational consequence:** restoring the old `.env` also means new
configuration keys introduced by a release are **not** added automatically.
The operator must add them after the update, or the application may fail on a
missing setting. Document this in the release notes and in the runbook. For the
same reason, a `.env` change committed to the repository will be overwritten by
the saved production copy; make configuration changes in the production file
explicitly, not by committing `.env`.

### 7.9 Locking

- Lock file: `writable/cache/self-update.lock`.
- `fopen(..., 'c')`, then `flock(LOCK_EX | LOCK_NB)`.
- If the lock cannot be taken, return a refusal immediately. Do not queue, do
  not wait, do not busy-loop.
- Release with `LOCK_UN` and close in `finally`, even if the update throws.
- The lock is per server and relies on a local filesystem. `flock` over NFS is
  unreliable; do not put `writable/cache` on a network share.
- Reference nuance: failing to open the lock file returns the same "another
  update is already running" message as a held lock. In a new implementation,
  distinguish "cannot create/open the lock file" from "lock held" so a
  permissions problem is not misdiagnosed.

The lock protects `apply()` only. Concurrent checks do not modify the working
tree: they fetch remote-tracking refs and compare commits. The lock also cannot
stop a person or another deployment tool from running `git pull` in the same
working tree at the same time; operational discipline is still required.

### 7.10 Database backup

Contract:

- Run **after** all refusal gates and **before** any working-tree change.
- Return a file name and size, or throw.
- A throw becomes: `Could not create a database backup, so nothing was changed: …`.
- The backup remains on disk even if the later pull fails, so the operator has
  a recovery point.
- In the reference, `DbBackupService` writes `.sql.part` and renames only when
  complete. It tries `mysqldump` first and falls back to a streamed PHP dumper
  that omits routines and triggers. It passes the password via `MYSQL_PWD`, not
  argv, and prunes to `miso.backupRetention`.

For a new application, use whatever backup tool is reliable: `mysqldump`,
`pg_dump`, a managed snapshot, or a storage-level snapshot. The essential
properties are **blocking**, **verified non-empty**, **consistent enough to
restore**, and **failure cancels the update**.

### 7.11 Migrations

After a successful pull:

1. Run the application's non-interactive migration command.
2. Capture whether it succeeded and its message.
3. If migrations fail, do **not** try to undo the code. Report a partial
   failure that says exactly what happened:
   `Code updated to <to>, but migrations failed: <message>`.
4. Return the raw migration result for the audit row.

Why not roll back code? A code rollback can be worse: the old code may not run
against a half-migrated schema, and automatic rollback obscures the state. The
operator must decide, with the backup available.

The reference uses `MigrationRunner::migrate()`, which runs all pending
migrations as one batch under a MySQL advisory lock and stops at the first
failure (migrations already applied are recorded). In another app, call the
framework's migration command (for example `php spark migrate`,
`php artisan migrate --force`, `python manage.py migrate --noinput`, or
`rake db:migrate`).

**Important:** because the "already up to date" branch returns before the
migration step, the reference will not run pending migrations when there is no
new commit. A migration that failed on a previous update, or a file added
without a new commit, is not retried by clicking **Update now** again. Use the
framework's migration console or the improvement in §18.2.

**Do not run dependency installers or asset builds here** unless the design
explicitly includes them, with their own timeouts, failure handling, and
rollback story. A pull that silently runs Composer is a much larger risk and
much slower than the feature's 60-second command budget.

---

## 8. HTTP layer

### 8.1 Routes

All routes live inside the authenticated administrative group. POST routes pass
through the global CSRF filter.

| Method | Path | Controller action | Purpose |
|---|---|---|---|
| `GET` | `updates` | `index` | Page load; local state only |
| `POST` | `updates/check` | `check` | Fetch remote and compare |
| `POST` | `updates/apply` | `apply` | Backup, pull, migrate |
| `POST` | `updates/credential` | `saveCredential` | Save/replace Git credential |
| `POST` | `updates/credential/delete` | `forgetCredential` | Remove credential |
| `POST` | `updates/branch` | `saveBranch` | Store chosen branch |
| `POST` | `updates/branches` | `loadBranches` | Read branch names from remote |

Example (CodeIgniter 4):

```php
$routes->group('dakoii', ['filter' => 'dakoii'], static function (RouteCollection $routes): void {
    $routes->get('updates', 'Dakoii\Updates::index');
    $routes->post('updates/check', 'Dakoii\Updates::check');
    $routes->post('updates/apply', 'Dakoii\Updates::apply');
    $routes->post('updates/credential', 'Dakoii\Updates::saveCredential');
    $routes->post('updates/credential/delete', 'Dakoii\Updates::forgetCredential');
    $routes->post('updates/branch', 'Dakoii\Updates::saveBranch');
    $routes->post('updates/branches', 'Dakoii\Updates::loadBranches');
});
```

### 8.2 Controller actions

#### `index()`

- Read `status(false)`.
- Read credential metadata (username and saved date only).
- Read the saved branch list.
- Read history and filter to `self_update`.
- Render the page. No network call.

#### `check()`

- Call `status(true)`.
- On `error`, flash the error.
- Otherwise flash either `N new commit(s) available on <branch>.` or
  `This install is up to date.`
- Redirect back to the page (POST-Redirect-GET).

The reference does not audit checks and does not rate-limit them. When porting,
consider throttling checks as well; each one is a network operation.

#### `apply()`

1. Throttle: 3 attempts per portal account per minute.
2. Compare the posted `confirm` value with the constant `UPDATE` using
   `hash_equals()`. Do not use `==`.
3. On mismatch, audit an error and flash:
   `Type UPDATE exactly to confirm the update.`
4. Call `apply()` inside `try/catch(Throwable)`. On an unexpected throw, log it
   and return a generic message; never show a stack trace or command line.
5. Audit `success` or `error`, with the new commit when available.
6. Flash the result and redirect.

The phrase check happens **before** the service is called, so a bad phrase
cannot create a backup, take the lock, or touch Git.

#### `saveCredential()`

1. Throttle: 10 attempts per portal account per minute.
2. Read username and token from POST.
3. Validate both with `GitCredentialService::validate()`.
4. On validation errors, audit and flash the messages; save nothing.
5. On write failure, log the detail and flash a safe message.
6. On success, audit the username only — **never the token** — and flash a
   notice suggesting **Check for updates** to test it.

#### `forgetCredential()`

1. Throttle: 10 per minute.
2. Delete the file.
3. Audit `GitHub credential removed.`
4. Flash and redirect.

#### `saveBranch()`

1. Read the branch name.
2. `UpdateSettingsService::setBranch()` validates and writes atomically.
3. On failure, audit and flash the validation message.
4. On success, audit and flash which branch is now followed, with the reminder
   that the checkout must be on that branch.

#### `loadBranches()`

1. Throttle: 10 per minute (shared credential key in the reference).
2. Call `remoteBranches()`.
3. On failure, audit and flash the error.
4. On an empty list, flash that the remote returned no branches; do not
   overwrite the saved list.
5. On success, store the list and flash the count.

### 8.3 Throttling keys

The reference keys the throttler by portal user:

```php
'dakoii-updates-' . session()->get(DakoiiAuthService::SESSION_USER_ID)
'dakoii-credential-' . session()->get(DakoiiAuthService::SESSION_USER_ID)
```

Per-account keys prevent one logged-in operator from exhausting a shared
IP-based bucket and make the limit meaningful when several operators share an
office IP. Add an IP-based outer limit if the portal is exposed to the public
internet.

### 8.4 Status codes and responses

The reference is a classic server-rendered form flow:

- Successful POST → `302` redirect to `GET /updates`, with flash data.
- Validation/refusal → `302` redirect with a flash error.
- Guest → redirect to the portal sign-in.
- CSRF failure → framework response (typically `403`).
- No JSON API. If the new application is a SPA, return a JSON envelope
  instead, but keep the same server-side checks:

```json
{
    "ok": false,
    "code": "dirty_worktree",
    "message": "Tracked files have local changes on the server."
}
```

Do not expose raw Git stderr to an untrusted client. Keep the detailed message
in the audit/log and return a safe, actionable message.

---

## 9. User interface

### 9.1 Page structure

The page has six panels in this order:

1. **Hero** — what the page does; the configured remote and followed branch;
   the fast-forward, backup, and migration promise.
2. **This install** — commit, branch, remote, local edits; **Check for updates**.
3. **Apply update** — warning when detached or on the wrong branch; a text input
   that must equal `UPDATE`; **Update now**.
4. **GitHub credential** — saved/not-saved state; username + token fields;
   save/replace and remove. Explains when the panel can be left empty.
5. **Repository branch** — current followed branch, checkout match badge,
   branch select or text input, **Save branch**, **Load branches from GitHub**.
6. **Recent update attempts** — when, result badge, details.

In the reference layout, the navigation entry is:

```php
'updates' => ['label' => 'Updates', 'url' => site_url('dakoii/updates')],
```

### 9.2 States to design for

| State | What the page must show |
|---|---|
| No credential saved, SSH works | "No credential is saved here. The server may still authenticate with an SSH deploy key." Do not imply the update will fail. |
| Credential saved | Username and saved date; never the token. |
| Git unreadable | A single clear alert. Do not show "branch: unknown" as if it were a branch mismatch. |
| Detached HEAD | Explain that the install is not on a branch and which branch to check out. |
| Wrong branch | Name both the current and followed branches. |
| Dirty tree | Explain that tracked files have local edits and must be committed or discarded. |
| Remote unreachable | Show the local state plus the remote error and remedy. |
| No branches loaded | Fall back to a text input. |
| Branch list loaded but current branch absent | Show the current branch as an extra option marked "(not on the remote)" so the select still reflects reality. |
| No history | "No updates have been attempted from this portal yet." |
| Backup failed | The update did not run; show the backup error. |
| Pull failed | The code was not changed. The service returns the backup name, but the reference page does not show it; a port should display it. |
| Migrations failed | The code was updated; be explicit that schema work failed and the backup exists. |

This table is the target state design. The reference does not display the
backup file name in any flash message, so treat the backup-related wording as a
small improvement when porting.

### 9.3 Confirmation control

- Label: "Type `UPDATE` to confirm".
- `<input required pattern="UPDATE">` gives immediate browser feedback.
- The server must still compare with `hash_equals()`; the pattern attribute is
  not a security control.
- Consider disabling the button with JavaScript until the phrase matches, but
  never rely on that. The reference keeps the button enabled and lets browser
  validation block submission.

### 9.4 Accessibility and safety

- Flash errors use `role="alert"`; successes use `role="status"`.
- Every input has a visible `<label>`.
- The credential token field uses `type="password"`,
  `autocomplete="new-password"`, and `spellcheck="false"`.
- Result badges have text, not color alone.
- Use `esc()` (or the framework's HTML escaper) for every value; the page
  displays commit messages, branch names, error text, and usernames.
- Do not put the token in a hidden field, a data attribute, or the page source.
- Add `noindex` to the admin layout; this page should never be searchable.

### 9.5 Suggested wireframe

```
┌──────────────────────────────────────────────────────────────┐
│ System administration                                        │
│ Updates                                                      │
│ Pull the latest committed code from origin/main. Only        │
│ fast-forward updates. A database backup is taken first.      │
├───────────────────────────────┬──────────────────────────────┤
│ This install                  │ Apply update                 │
│ Commit    abc1234             │ ⚠ checkout is on develop,    │
│ Branch    main                │   not main. Updates refused. │
│ Remote    https://***@github… │                              │
│ Edits     None                │ Type UPDATE to confirm       │
│ [Check for updates]           │ [____________________]       │
│                               │ [Update now] (danger)        │
├───────────────────────────────┴──────────────────────────────┤
│ GitHub credential                                            │
│ Saved for anziinols on 2026-11-04 10:30.                     │
│ Username [__________]  Token [__________]                    │
│ [Replace credential]  [Remove credential]                    │
├──────────────────────────────────────────────────────────────┤
│ Repository branch                                            │
│ Following main [checked out]                                 │
│ Branch [ main ▾ ]  [Save branch]                             │
│ [Load branches from GitHub]                                  │
├──────────────────────────────────────────────────────────────┤
│ Recent update attempts                                       │
│ When              Result   Details                           │
│ 2026-11-04 10:31  success  Updated from abc1234 to def5678.  │
└──────────────────────────────────────────────────────────────┘
```

---

## 10. Security model

### 10.1 Controls in the reference

| Control | Implementation | Notes |
|---|---|---|
| Authentication | `dakoii` route filter | Portal session only; not the app's end-user session. Guests redirect to sign-in. |
| Session freshness | Filter checks idle timeout and that the account still exists | A stale session claim never grants access. |
| Authorization | The entire route group is administrative | There is no separate role check inside the controller; the filter is the gate. In a new app, require an explicit admin role. |
| CSRF | Global `csrf` filter on POST | The page uses `csrf_field()` in every form. |
| Typed confirmation | `hash_equals('UPDATE', $given)` | Prevents a stray click; not an authorization control. |
| Rate limiting | 3 applies/min and 10 credential writes/min per account | Checks and branch saves are not throttled in the reference; loading branches shares the 10/min credential limit. |
| Command injection | Arg-array `proc_open`, no shell | Request data never becomes shell syntax. |
| Branch injection | `isValidBranch()` before persistence; branch still passed as one argv element | Conservative subset of `git check-ref-format`. |
| Fast-forward only | `git pull --ff-only` | Diverged history is refused, not overwritten. |
| Dirty-tree refusal | `git status --porcelain --untracked-files=no` | Prevents overwriting server hotfixes. |
| Secret storage | `0600` file, `0700` directory, outside repo/DB | Token never enters a database backup. |
| Secret display | Only username + mtime are read back | Token is never rendered. |
| URL redaction | `preg_replace('#//[^/@]+@#', '//***@', $url)` | Hides `user:token@` in the Remote row. The raw URL can still exist in `.git/config`; do not put a token there. |
| Error detail | Git stderr is truncated to 500 characters for expected refusals; unexpected exceptions are logged and replaced with a generic message | Shows enough to fix auth/network problems without exposing a stack trace. |
| Audit | Append-only rows, `record()` never throws | Includes apply refusals and failures; throttle/CSRF rejections are not audited. |
| Locking | Non-blocking `flock` | One update at a time. |
| Timeouts | 60 s per Git command | No hung worker. |
| No-prompt Git | `GIT_TERMINAL_PROMPT=0`, SSH `BatchMode` | Fails fast instead of hanging. |

### 10.2 What this feature does not protect against

State these plainly in the new application's documentation:

- **A compromised administrator account.** The attacker can update, change the
  branch, or replace the credential. Protect the admin account with strong
  authentication; add MFA if the platform supports it.
- **A compromised upstream repository.** The feature pulls whatever the branch
  contains. Protect the repository with branch protection, required reviews, and
  limited write access. Optional hardening: require signed commits or a release
  tag, but the reference does not verify them.
- **Malicious local Git hooks.** `git pull` can run a `post-merge` hook that
  already exists on the server. The remote cannot add hooks by pushing, but a
  local compromise can. Keep the working tree writable only by the web user and
  trusted deployers. Optionally set `core.hooksPath` to an empty, read-only
  directory if no hooks are needed.
- **A malicious dependency update.** The feature does not run Composer/npm, so
  it does not install new dependencies. If the app requires `composer install`
  after a pull, that is a separate, riskier feature.
- **Partial file checkout after a crash.** Git aims for atomicity but a killed
  process can leave a mixed tree. Recovery is `git status`, then re-run the
  update or check out the previous commit manually. The database backup does not
  restore files.
- **A wrong branch choice.** The operator can select a branch that exists but is
  not intended for production. Use repository branch protection and restrict who
  can change the setting.
- **Secrets in Git history.** Redaction only protects the page. A token committed
  to the repository is already exposed.

### 10.3 Security review checklist for a port

- [ ] Admin authentication is enforced by middleware, not by hiding the link.
- [ ] An explicit admin role is checked server-side.
- [ ] CSRF applies to every mutating route.
- [ ] Git is invoked without a shell.
- [ ] The remote, branch, and binary cannot be set by request parameters.
- [ ] Branch names are validated before use.
- [ ] Fast-forward is enforced.
- [ ] Local changes block the update.
- [ ] A backup is required before mutation.
- [ ] Production config is preserved.
- [ ] One update runs at a time.
- [ ] Git commands have timeouts and a non-interactive environment.
- [ ] Credentials are stored outside the repository and database, with
      restrictive permissions.
- [ ] Tokens are never returned to the browser or written to logs.
- [ ] Remote URLs are redacted in output.
- [ ] Errors are safe for the page; details go to logs.
- [ ] Every apply attempt is audited, including refusals.
- [ ] Rate limits exist on apply and credential writes.
- [ ] Direct web access to the writable/credential directory is denied.

---

## 11. Implementation plan for a new app

The steps below are ordered so each one can be tested before the next depends on
it. They are framework-neutral; §12 gives CodeIgniter 4 skeletons.

### Phase 0 — Decide before writing code

Answer these in the new application's design document:

1. **Deployment model.** Is the app a Git checkout on the server? If no, stop;
   use a release/artifact process instead.
2. **Who may update?** Name the role or permission. Prefer a dedicated
   `deploy` permission over "any admin".
3. **What is the production configuration file?** `.env`, `config/local.php`,
   environment variables, or a secrets manager. Decide what must survive a pull.
4. **What is the backup command?** Test a restore, not just a dump.
5. **What is the migration command?** Confirm it is non-interactive and safe to
   run from a web request.
6. **What is the rollback story?** Manual Git checkout plus database restore is
   acceptable if documented. Automated rollback is not required.
7. **Is there a maintenance mode?** If migrations can break the running app,
   plan how to enter and leave it.
8. **Where will audit rows live?** Reuse an existing table or create one.
9. **What is the Git host and auth method?** SSH deploy key is preferred; HTTPS
   token is the fallback.
10. **What are the time limits?** A 60-second command timeout is reasonable for
    a small repository. A large repository or slow network may need more.

### Phase 1 — Prepare the server

1. Deploy by `git clone`, not by copying files.
2. Confirm the web user can run Git and write the working tree.
3. Configure a read-only deploy key or a scoped HTTPS token.
4. Run a manual `git fetch` and `git pull --ff-only` as the web user.
5. Confirm the backup command succeeds and produces a non-empty file.
6. Confirm the migration command runs without prompts.
7. Add `writable/`-equivalent directories and ignore rules.

**Done when:** the web user can fetch, pull, back up, and migrate from a shell
without a password prompt.

### Phase 2 — Build the state services

1. **Settings service** — read/write chosen branch and cached branch list;
   atomic write; corrupt file falls back to defaults.
2. **Credential service** — validate, save with restrictive permissions, read
   back only non-secret metadata, delete, and produce Git credential arguments.

**Done when:** unit tests cover corrupt settings, invalid branch names, atomic
replacement, credential validation, and permissions.

### Phase 3 — Build the core update service

Implement in this order:

1. `status(false)` — local state only.
2. Branch detection with fallbacks.
3. Dirty-tree check with preserved files.
4. `status(true)` — fetch and comparison.
5. `remoteBranches()`.
6. `commandFor()` and the process runner with timeout/exit-code handling.
7. Locking.
8. `apply()` refusal gates (without mutation).
9. Backup call.
10. Config preservation.
11. `git pull --ff-only`.
12. Migration call and partial-failure result.

**Done when:** a fake runner can simulate every refusal and the success path,
and a real repository is read correctly. No HTTP code is needed yet.

### Phase 4 — Build the HTTP layer

1. Controller actions mapped to the routes in §8.1.
2. Confirmation phrase and rate limits.
3. Flash/JSON responses.
4. Audit writes for apply, branch, and credential actions.
5. Safe error handling: catch `Throwable`, log, return a generic message.

**Done when:** a guest is redirected, a non-admin is refused, a bad CSRF token
fails, a bad phrase does not call the service, and every outcome produces the
right flash message.

### Phase 5 — Build the UI

1. Install-state panel.
2. Apply panel with confirmation.
3. Credential panel.
4. Branch panel.
5. History panel.
6. Empty, error, and warning states from §9.2.

**Done when:** the page loads without contacting the remote, every value is
escaped, and the token never appears in the HTML.

### Phase 6 — Integrate and verify

1. Add the navigation item, visible only to the correct role.
2. Add ignore rules and web-server denies.
3. Run the full test suite.
4. Perform a staging update: make a commit, check, apply, verify the new code
   and the migration.
5. Test every refusal: wrong branch, detached HEAD, dirty tree, bad credential,
   unreachable remote, backup failure.
6. Document the operator runbook.

**Done when:** §19's acceptance checklist passes on staging.

### Phase 7 — Go live

1. Tag the current production commit so it can be checked out manually.
2. Take a manual backup and verify it restores on a scratch database.
3. Confirm the deploy key/token is read-only.
4. Apply one trivial commit through the page.
5. Verify the application, the logs, and the audit history.
6. Keep a shell window open with a known-good commit during the first real
   update.

---

## 12. Code skeletons

These are compact, framework-specific illustrations of the important parts.
They are not a replacement for the reference source. Adapt names and error
messages to the new application.

### 12.1 Configuration

```php
class Deploy extends BaseConfig
{
    public string $gitBinary    = 'git';
    public string $updateRemote = 'origin';
    public string $updateBranch = 'main';
    public int    $gitTimeout   = 60;
}
```

```dotenv
deploy.gitBinary = /usr/bin/git
deploy.updateRemote = origin
deploy.updateBranch = main
```

Validate at startup or in the service: the binary must exist, the remote must be
a configured name (not a URL from the request), and the branch must pass
`isValidBranch()`.

### 12.2 Audit migration (portable SQL)

```sql
CREATE TABLE deployment_audit (
    id          CHAR(26)     NOT NULL,
    user_id     CHAR(26)     NULL,
    action      VARCHAR(32)  NOT NULL,
    from_commit VARCHAR(64)  NULL,
    to_commit   VARCHAR(64)  NULL,
    backup_file VARCHAR(255) NULL,
    result      ENUM('success', 'error') NOT NULL,
    message     TEXT         NULL,
    created_at  DATETIME     NOT NULL,
    PRIMARY KEY (id),
    KEY idx_deployment_audit_created (created_at),
    KEY idx_deployment_audit_user (user_id)
) ENGINE=InnoDB;
```

If reusing the reference `migration_audit`, keep its schema and use
`version` for the new commit. A dedicated table is clearer.

### 12.3 Atomic JSON settings

```php
public function setBranch(string $branch): void
{
    $branch = trim($branch);

    if (! self::isValidBranch($branch)) {
        throw new RuntimeException('That is not a valid Git branch name.');
    }

    $data = $this->read();
    $data['branch'] = $branch;
    $this->write($data);
}

private function write(array $data): void
{
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

    if ($json === false) {
        throw new RuntimeException('The update settings could not be encoded.');
    }

    $temp = $this->path . '.tmp';
    $handle = @fopen($temp, 'wb');

    if ($handle === false) {
        throw new RuntimeException('The settings directory is not writable.');
    }

    fwrite($handle, $json . "\n");
    fclose($handle);

    if (! @rename($temp, $this->path)) {
        @unlink($temp);
        throw new RuntimeException('The update settings could not be saved.');
    }
}
```

### 12.4 Credential store

```php
public function save(string $username, string $token): void
{
    $errors = self::validate($username, $token);

    if ($errors !== []) {
        throw new RuntimeException(implode(' ', $errors));
    }

    $this->ensureDirectory(); // mkdir 0700

    $temp = $this->path() . '.tmp';
    $line = 'https://' . $username . ':' . $token . '@github.com' . "\n";
    $handle = @fopen($temp, 'wb');

    if ($handle === false) {
        throw new RuntimeException('The credential file could not be created.');
    }

    @chmod($temp, 0600); // before writing the secret
    fwrite($handle, $line);
    fclose($handle);

    if (! @rename($temp, $this->path())) {
        @unlink($temp);
        throw new RuntimeException('The credential file could not be saved.');
    }

    @chmod($this->path(), 0600);
}
```

```php
public function gitConfigArgs(): array
{
    if (! $this->exists()) {
        return [];
    }

    $path = str_replace('\\', '/', $this->path());

    if (str_contains($path, ' ')) {
        $path = '"' . $path . '"';
    }

    return [
        '-c', 'credential.helper=',
        '-c', 'credential.helper=store --file=' . $path,
    ];
}
```

### 12.5 Status, reduced to the essential logic

```php
public function status(bool $fetch = true): array
{
    $remote = $this->config->updateRemote;
    $branch = $this->settings->branch();
    $state  = [
        'expectedBranch' => $branch,
        // ...remaining defaults from §7.2...
    ];

    try {
        $state['commit']        = $this->git(['rev-parse', '--short', 'HEAD']);
        $state['branch']        = $this->detectBranch();
        $state['detached']      = $state['branch'] === '';
        $state['branchMatches'] = ! $state['detached']
            && $state['branch'] === $state['expectedBranch'];
        $state['dirty']         = $this->hasLocalChanges();
        $state['remoteUrl']     = $this->remoteUrl();
    } catch (RuntimeException $e) {
        $state['error'] = 'The local Git repository could not be read: ' . $e->getMessage();

        return $state;
    }

    if (! $fetch) {
        return $state;
    }

    try {
        $this->git(['fetch', '--quiet', $remote, $branch]);

        $state['remoteCommit']  = $this->git(['rev-parse', '--short', $remote . '/' . $branch]);
        $state['behind']        = (int) $this->git(['rev-list', '--count', 'HEAD..' . $remote . '/' . $branch]);
        $state['latestSubject'] = $this->git(['log', '-1', '--format=%s', $remote . '/' . $branch]);
        $state['available']     = $state['behind'] > 0;
    } catch (RuntimeException $e) {
        $state['error'] = 'The remote could not be reached: '
            . $e->getMessage()
            . $this->remoteRemedy($e->getMessage());
    }

    return $state;
}
```

### 12.6 Apply, reduced to the essential order

```php
public function apply(): array
{
    $lock = $this->acquireLock();

    if ($lock === null) {
        return ['success' => false, 'message' => 'Another update is already running. Wait for it to finish.'];
    }

    try {
        $state = $this->status(true);

        if ($state['error'] !== null) {
            return ['success' => false, 'message' => 'Update refused: ' . $state['error']];
        }

        if ($state['detached']) {
            return ['success' => false, 'message' => 'Update refused: this install is not on a branch (detached HEAD). Check out "' . $state['expectedBranch'] . '" first.'];
        }

        if (! $state['branchMatches']) {
            return ['success' => false, 'message' => 'Update refused: this install is on branch "' . $state['branch'] . '", not "' . $state['expectedBranch'] . '".'];
        }

        if ($state['dirty']) {
            return ['success' => false, 'message' => 'Update refused: tracked files have local changes on the server. Commit or discard them first, then try again.'];
        }

        if (! $state['available']) {
            return ['success' => true, 'message' => 'Already up to date.', 'from' => $state['commit'], 'to' => $state['commit']];
        }

        try {
            // Adapter around the app's database backup service.
            $backup = $this->backup()->backup();
        } catch (RuntimeException $e) {
            return ['success' => false, 'message' => 'Could not create a database backup, so nothing was changed: ' . $e->getMessage()];
        }

        $from      = $state['commit'];
        $preserved = $this->preserveProductionFiles();

        try {
            $this->resetTrackedProductionFiles();
            $this->git(['pull', '--ff-only', $this->config->updateRemote, $state['expectedBranch']]);
        } catch (RuntimeException $e) {
            $this->restoreProductionFiles($preserved);

            return [
                'success' => false,
                'message' => 'The pull failed and the code was not changed: ' . $e->getMessage(),
                'backup'  => $backup['file'],
            ];
        }

        $this->restoreProductionFiles($preserved);
        $to = $this->git(['rev-parse', '--short', 'HEAD']);

        // Adapter around the app's non-interactive migration runner.
        $migrations = $this->migrations()->migrate();
        $ok         = ($migrations['success'] ?? true) !== false;

        return [
            'success'    => $ok,
            'message'    => $ok
                ? 'Updated from ' . $from . ' to ' . $to . '.'
                : 'Code updated to ' . $to . ', but migrations failed: ' . ($migrations['message'] ?? 'see the audit log.'),
            'from'       => $from,
            'to'         => $to,
            'backup'     => $backup['file'],
            'migrations' => $migrations,
        ];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
```

### 12.7 Process runner

```php
private function runGit(array $args): string
{
    $command = array_merge(
        [$this->config->gitBinary],
        $this->credentials->gitConfigArgs(),
        $args,
    );

    $process = @proc_open($command, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes, ROOTPATH, null);

    if (! is_resource($process)) {
        throw new RuntimeException('git could not be started. Check the git binary setting.');
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $stderr = '';
    $start  = time();
    $exit   = null;

    while (true) {
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        $status  = proc_get_status($process);

        if (! $status['running']) {
            $exit = $status['signaled']
                ? 128 + (int) ($status['termsig'] ?? 0)
                : (int) ($status['exitcode'] ?? 0);
            break;
        }

        if (time() - $start > $this->config->gitTimeout) {
            proc_terminate($process);
            proc_close($process);

            throw new RuntimeException('git ' . $args[0] . ' timed out after ' . $this->config->gitTimeout . ' seconds.');
        }

        usleep(100000);
    }

    $stdout .= (string) stream_get_contents($pipes[1]);
    $stderr .= (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    $closed = proc_close($process);

    // proc_close() only knows the exit code when the status was not read
    // first; on Linux it returns -1 in that case.
    if ($exit === -1 && $closed !== -1) {
        $exit = $closed;
    }

    if ($exit === -1) {
        $exit = trim($stderr) === '' ? 0 : 1;
    }

    if ($exit !== 0) {
        $detail = trim($stderr) !== '' ? trim($stderr) : 'exit code ' . $exit;

        throw new RuntimeException('git ' . $args[0] . ' failed: ' . mb_substr($detail, 0, 500));
    }

    return trim($stdout);
}
```

### 12.8 Controller essentials

```php
private const APPLIES_PER_MINUTE = 3;
public const CONFIRM_PHRASE = 'UPDATE';

public function apply(): RedirectResponse
{
    $target = site_url('admin/updates');
    $key    = 'updates-' . session()->get('admin_id');

    if (! service('throttler')->check($key, self::APPLIES_PER_MINUTE, MINUTE)) {
        return redirect()->to($target)->with('error', 'Too many update attempts. Wait a minute and try again.');
    }

    $given = trim((string) $this->request->getPost('confirm'));

    if (! hash_equals(self::CONFIRM_PHRASE, $given)) {
        $this->audit('error', 'Update not started: the confirmation phrase did not match.');

        return redirect()->to($target)->with('error', 'Type ' . self::CONFIRM_PHRASE . ' exactly to confirm the update.');
    }

    try {
        $result = (new SelfUpdateService())->apply();
    } catch (Throwable $e) {
        log_message('error', 'Self-update failed: {message}', ['message' => $e->getMessage()]);
        $result = ['success' => false, 'message' => 'The update failed unexpectedly. See the application log.'];
    }

    $this->audit($result['success'] ? 'success' : 'error', $result['message'], $result['to'] ?? null);

    return $result['success']
        ? redirect()->to($target)->with('notice', $result['message'])
        : redirect()->to($target)->with('error', $result['message']);
}
```

### 12.9 Form

```html
<form method="post" action="<?= esc(site_url('admin/updates/apply'), 'attr') ?>">
    <?= csrf_field() ?>
    <label for="confirm">Type <code>UPDATE</code> to confirm</label>
    <input id="confirm" name="confirm" type="text" autocomplete="off" required pattern="UPDATE">
    <button type="submit">Update now</button>
</form>
```

### 12.10 Service registration and test seam

```php
public static function gitCredentials(bool $getShared = true)
{
    return $getShared
        ? static::getSharedInstance('gitCredentials')
        : new GitCredentialService();
}

public static function updateSettings(bool $getShared = true)
{
    return $getShared
        ? static::getSharedInstance('updateSettings')
        : new UpdateSettingsService();
}
```

The shared-instance pattern lets feature tests inject temporary directories and
settings files without touching production `writable/`.

---

## 13. Porting to another stack

### 13.1 Invariant contract

No matter the language or framework, the implementation needs these pieces:

| Piece | Contract |
|---|---|
| Config | Git binary, remote name, default branch, timeout, backup settings. |
| Status | Current commit, branch, detached state, dirty state, remote URL, ahead/behind, latest subject, error. |
| Refusal gates | Error → detached → wrong branch → dirty → up to date → backup → pull → migrations. |
| Process runner | Arg array, cwd = app root, non-interactive env, timeout, exit code, stderr capture. |
| Credential store | Secret outside repo/DB, restrictive permissions, never returned to the client. |
| Settings store | Chosen branch + cached list, atomic write, corrupt-safe read. |
| Lock | One update at a time, non-blocking, released in `finally`. |
| Backup | Verified, blocking, fail-closed. |
| Migration | Non-interactive, captures result, partial failure reported. |
| Audit | Append-only, records actor/action/commit/result/message, never breaks the action. |
| HTTP | Auth, CSRF, confirmation, rate limit, safe messages, redirect/flash or JSON. |

### 13.2 Framework mapping

| Concern | CodeIgniter 4 (reference) | Laravel | Symfony | Node/Express | Django | Rails |
|---|---|---|---|---|---|---|
| Config | `Config\Miso` + `.env` | `config/deploy.php` + `.env` | `config/services.yaml` + env | `config` module + env | `settings.py` | `config/initializers` |
| Auth gate | `dakoii` filter | `auth` + `can:deploy` middleware | `IS_AUTHENTICATED_FULLY` + voter | session/JWT middleware | `@login_required` + permission check | `before_action :require_admin` |
| CSRF | global `csrf` filter | `VerifyCsrfToken` | CSRF form protection | `csrf-csrf` or framework middleware | `CsrfViewMiddleware` | `protect_from_forgery` |
| Subprocess | `proc_open([...])` | `Symfony\Component\Process\Process` with array | `Process([...])` | `child_process.execFile` / `spawn` (no shell) | `subprocess.run([...], check=True, timeout=60)` | `Open3.capture3(*cmd, chdir:)` |
| Lock | `flock` | `Cache::lock` or `flock` | `LockFactory` | `proper-lockfile` or `flock` | `fcntl.flock` | `File.flock` |
| Backup | `DbBackupService` | `mysqldump`/`pg_dump` via Process | same | `mysqldump` via `execFile` | `pg_dump` via `subprocess` | `system("pg_dump ...")` |
| Migrations | `MigrationRunner` | `Artisan::call('migrate', ['--force' => true])` | `doctrine:migrations:migrate --no-interaction` | app-specific | `call_command('migrate', interactive=False)` | `ActiveRecord::Migrator` or `rake db:migrate` |
| Audit | `MigrationAuditModel` | Eloquent model | Doctrine entity | ORM/model | Django model | ActiveRecord model |
| Secret file | `writable/credentials/git-https` | `storage/app/private/git-https` | `var/credentials/git-https` | `var/credentials/git-https` | `var/credentials/git-https` | `storage/credentials/git-https` |
| Atomic write | temp + `rename` | temp + `rename` | `Filesystem::dumpFile` | temp + `rename` | temp + `os.replace` | temp + `File.rename` |

### 13.3 Language-neutral pseudocode

```text
function status(fetch):
    state = defaults()

    try:
        state.commit   = git("rev-parse", "--short", "HEAD")
        state.branch   = detect_branch()
        state.detached = state.branch == ""
        state.matches  = !state.detached && state.branch == settings.branch
        state.dirty    = git("status", "--porcelain", "--untracked-files=no")
                         has a non-preserved path
        state.remote   = redact(git("remote", "get-url", config.remote))
    catch GitError as e:
        state.error = "The local Git repository could not be read: " + e
        return state

    if !fetch:
        return state

    try:
        git("fetch", "--quiet", config.remote, settings.branch)
        state.remote_commit = git("rev-parse", "--short", remote_ref)
        state.behind        = int(git("rev-list", "--count", "HEAD.." + remote_ref))
        state.latest        = git("log", "-1", "--format=%s", remote_ref)
        state.available     = state.behind > 0
    catch GitError as e:
        state.error = "The remote could not be reached: " + e + remedy(e)

    return state
```

```text
function apply():
    lock = acquire_nonblocking()
    if lock == null:
        return failure("Another update is already running.")

    try:
        state = status(fetch=true)

        if state.error:      return failure("Update refused: " + state.error)
        if state.detached:   return failure("Detached HEAD; check out " + expected)
        if !state.matches:   return failure("On branch " + state.branch + ", not " + expected)
        if state.dirty:      return failure("Tracked files have local changes.")
        if !state.available: return success("Already up to date.")

        try:
            backup = create_backup()          # fail closed
        catch e:
            return failure("Could not back up; nothing changed: " + e)

        preserved = snapshot_production_config()

        try:
            reset_tracked_production_config()
            git("pull", "--ff-only", config.remote, expected)
        catch e:
            restore_production_config(preserved)
            return failure("Pull failed; code unchanged: " + e, backup)

        restore_production_config(preserved)
        new_commit = git("rev-parse", "--short", "HEAD")
        migrations = run_migrations()

        return result(
            success = migrations.ok,
            message = migrations.ok
                ? "Updated from " + state.commit + " to " + new_commit
                : "Code updated to " + new_commit + ", but migrations failed: " + migrations.message,
            from = state.commit,
            to = new_commit,
            backup = backup,
            migrations = migrations,
        )
    finally:
        release(lock)
```

### 13.4 If the app cannot run Git

Do not fake it. A page that copies files from GitHub's ZIP API or overwrites
files over FTP is a different feature with a different threat model. If you
cannot have a Git working tree, consider:

- A CI pipeline that builds and deploys an artifact.
- A release directory plus a symlink switch (atomic, easy to roll back).
- A managed platform's deployment mechanism.

The rest of this guide still applies conceptually (backup, config preservation,
audit, confirmation), but the Git-specific gates do not.

### 13.5 If the app uses environment variables, not `.env`

The preservation step changes. Environment variables set by the process manager
(PHP-FPM pool, systemd, container) are not touched by `git pull` and need no
snapshot. Still verify that the repository does not contain a file that
overwrites them on boot.

### 13.6 If the app uses a different database

Replace the backup command and restore procedure. The contract is unchanged:
dump must be complete, non-empty, and restorable. For PostgreSQL, use
`pg_dump --format=custom` and test `pg_restore`. For SQLite, use the online
backup API or copy while the database is quiesced; a plain file copy during
writes can be inconsistent.

### 13.7 If the app uses a framework migration command

Call it with the non-interactive flag. Capture stdout/stderr and the exit code.
Never parse human output to decide success; use the exit code. If the command
prompts for confirmation in production (Laravel does), pass the force flag
explicitly and document it.

---

## 14. Server and repository setup

For the Miso-specific version of this setup (including cPanel notes), see
`Miso_Build_Guide.md` §14.12. The steps below are the portable version.

### 14.1 Confirm the working tree

As the web-server user:

```bash
cd /path/to/app
git rev-parse --is-inside-work-tree     # true
git remote -v                           # origin ...
git branch --show-current               # main
git status --porcelain --untracked-files=no   # empty
git fetch origin main                   # no prompt, exit 0
```

If Git reports `detected dubious ownership`, the repository is owned by a
different user than the one running Git. Fix ownership or, only if you
understand the risk, add a `safe.directory` entry for that exact path. Do not
disable ownership checks globally.

### 14.2 Permissions

```bash
# Example for a Debian-style PHP-FPM setup. Use the real user/group.
sudo chown -R www-data:www-data /path/to/app
sudo find /path/to/app -type d -exec chmod 755 {} \;
sudo find /path/to/app -type f -exec chmod 644 {} \;
sudo chmod -R u+rwX /path/to/app/.git
sudo chmod -R u+rwX /path/to/app/writable
```

`writable/credentials` should be `0700`; the credential file `0600`.

On SELinux systems, the web user may also need the correct file context for
`.git` and the writable directories. Check `audit2why`/`ausearch` after a
failed update rather than disabling SELinux.

On Windows/XAMPP, ACLs replace Unix modes. The Apache service account (often
`SYSTEM`) must be able to run Git and write the working tree. `chmod` calls in
PHP have limited effect; secure the folder with NTFS permissions and keep it
outside the web root.

### 14.3 SSH deploy key (recommended)

As the web-server user:

```bash
ssh-keygen -t ed25519 -C "app-update@$(hostname)" -f ~/.ssh/github_deploy -N ""
cat ~/.ssh/github_deploy.pub
```

Add the public key to the repository: **Settings → Deploy keys → Add deploy
key**, read-only (no write access).

Configure SSH:

```
Host github.com
    HostName github.com
    User git
    IdentityFile ~/.ssh/github_deploy
    IdentitiesOnly yes
```

If port 22 is blocked:

```
Host github.com
    HostName ssh.github.com
    Port 443
    User git
    IdentityFile ~/.ssh/github_deploy
    IdentitiesOnly yes
```

Then:

```bash
ssh-keyscan github.com >> ~/.ssh/known_hosts
ssh -T git@github.com          # "successfully authenticated" (no shell access)
cd /path/to/app
git remote set-url origin git@github.com:OWNER/REPO.git
git fetch origin main
git status                     # still on main, clean
```

`remote set-url` and `fetch` do not change the working tree. The production
`.env` is untouched.

### 14.4 HTTPS personal access token

Use a fine-grained token scoped to one repository with **Contents: Read-only**.
Do not put it in the remote URL: it would appear in `git remote -v`, in
`.git/config`, and potentially in process listings. Save it through the Updates
page, or use Git's credential store from the shell **as the web-server user**:

```bash
git config --global credential.helper store
printf 'protocol=https\nhost=github.com\nusername=%s\npassword=%s\n\n' \
  "USERNAME" "github_pat_xxx" | git credential approve
chmod 600 ~/.git-credentials
git fetch origin main
```

When a credential is saved in the portal, it takes precedence: the service
clears inherited helpers and points `store` at its own file.

### 14.5 Verify from the application's user

Run these as the web-server user, not as your own login:

```bash
sudo -u www-data git -C /path/to/app fetch origin main
sudo -u www-data git -C /path/to/app status --porcelain --untracked-files=no
sudo -u www-data /usr/bin/php /path/to/app/spark migrate:status
sudo -u www-data /usr/bin/mysqldump --version
```

A command that works as root but not as the web user will fail from the page.

### 14.6 Repository hardening

- Protect the deployment branch: require pull requests and reviews, forbid force
  pushes, and restrict who can merge.
- Use a read-only deploy key or a read-only token.
- Do not commit `.env`, tokens, database dumps, or credentials.
- Optionally require signed commits and verify them in CI, not in this page.
- Keep the repository small enough that a fetch and pull finish within the
  timeout.

### 14.7 Web-server deny rules

Deny direct access to the state directory and to `.git`. For Apache:

```apache
<Directory "/path/to/app/writable">
    Require all denied
</Directory>

<Directory "/path/to/app/.git">
    Require all denied
</Directory>
```

For Nginx:

```nginx
location ^~ /writable/ {
    deny all;
    return 404;
}

location ^~ /.git/ {
    deny all;
    return 404;
}
```

The application should not serve these files at all; this is defence in depth.

---

## 15. Operator runbook

### 15.1 First-time setup

1. Confirm the app is a Git checkout and the branch is correct.
2. Configure `gitBinary`, `updateRemote`, and `updateBranch`.
3. Set up the deploy key or save a token in the portal.
4. Open **Updates**. Confirm the commit, branch, remote, and "Local edits: None".
5. Click **Check for updates**. A private-repo auth error here means the
   credential is not working; fix it before attempting an update.
6. If the followed branch is wrong, choose the correct one and save it.
7. Apply a harmless commit on staging first.
8. Verify the backup file exists and can be restored on a scratch database.

### 15.2 Routine update

1. Merge and push to the deployment branch.
2. Open **Updates**.
3. Click **Check for updates**. Confirm the expected commit count and subject.
4. Type `UPDATE`.
5. Click **Update now**.
6. Wait. Do not refresh or click again; the lock refuses a second attempt, but a
   refresh only adds noise.
7. Read the result:
   - "Updated from X to Y" → success.
   - "Already up to date" → nothing to do.
   - A refusal → follow §15.3.
   - "Code updated … but migrations failed" → follow §15.4.
8. Verify the application: load the home page, sign in, hit a health endpoint,
   check the error log, and confirm the footer/version if the app shows one.
9. If PHP opcache does not validate timestamps, reload PHP-FPM. If the app
   caches config, routes, or views, clear that cache as well.

### 15.3 A refused update

Read the message; each maps to one fix:

| Message | Action |
|---|---|
| "Another update is already running" | Wait for the other request to finish. If it crashed, confirm no `git` process is running, then retry; the OS releases `flock` when the process dies. |
| "The local Git repository could not be read" | Run `git status` as the web user. Fix ownership, missing `.git`, or a broken Git binary. |
| "The remote could not be reached" | Test `git fetch` as the web user. Fix the network, deploy key, token, or host key. |
| "detached HEAD" | `git checkout <branch>` as the web user, confirm clean, retry. |
| "on branch X, not Y" | Either check out Y or change the followed branch in the page. Do not force. |
| "tracked files have local changes" | Inspect `git status`. Commit the change to the repository, or discard it deliberately. Do not `git clean` blindly. |
| "Could not create a database backup" | Fix the backup path, permissions, or `mysqldump` binary. Nothing was changed. |
| "The pull failed and the code was not changed" | Read the Git error. Common causes: divergent history, a new file that would be overwritten, or a network drop. Find the pre-update dump in `writable/backups/` (the reference controller does not show its name in the message). Verify `git status` and `git rev-parse HEAD` before retrying; a write failure can leave a partially updated tree even though the message says otherwise. |

### 15.4 After "code updated, but migrations failed"

The code is already new. Do not re-run the update blindly; it will say "already
up to date" and not retry migrations through this page (the reference only runs
migrations as part of an apply that pulled something). Options:

1. Read the audit row and the migration error.
2. Fix the migration file or the schema issue.
3. Run the migration command from the shell as the web user.
4. If the fix requires code, commit it and apply the next update.
5. If the application is broken, decide whether to restore the database backup
   and check out the previous commit. Do this deliberately; there is no
   one-click rollback.

**Porting improvement:** make the migration step retryable even when no new
commit is available, or add a separate "Run migrations" action. The reference
does not.

### 15.5 Manual rollback (last resort)

This is a manual recovery step, not something the feature does.

```bash
cd /path/to/app
git rev-parse --short HEAD          # note the bad commit
git checkout <known-good-commit>    # detached HEAD, application files change
# or: git checkout <branch> && git reset --hard <known-good-commit>
```

Then restore the database backup if the schema changed:

```bash
mysql -u USER -p DATABASE < writable/backups/DATABASE-backup-YYYY-MM-DD_HHMMSS.sql
```

Warnings:

- `git reset --hard` discards tracked local changes. Confirm there are none you
  need.
- Restoring the database discards data written since the backup. Announce the
  maintenance window.
- A detached checkout makes the Updates page refuse future updates until you
  check out a branch again.
- Test the restore procedure before you need it.

### 15.6 Credential rotation

1. Create the new token/deploy key.
2. Save it in the portal (or install the new key).
3. Click **Check for updates** to test it.
4. Revoke the old token/key at the provider.
5. If the check fails, the old credential is still valid until you revoke it;
   fix the new one first.

### 15.7 Branch change

1. Push the branch to the remote.
2. Click **Load branches from GitHub**.
3. Choose the branch and save.
4. Check out the same branch on the server:
   `git fetch origin <branch> && git checkout <branch>`.
5. Confirm the page shows "checked out" before applying an update.

Changing the setting alone does not move the checkout; the page refuses until
they match.

---

## 16. Testing

The reference suite lives in `tests/unit/SelfUpdateServiceTest.php`,
`tests/unit/UpdateSettingsServiceTest.php`, and
`tests/feature/DakoiiUpdatesTest.php`. Run it with the project's PHPUnit
binary, for example `php vendor/bin/phpunit`.

### 16.1 Unit tests with a fake Git runner

The reference test suite replaces Git with a callable. This is the highest-value
test seam because it can simulate states that are hard to create on a real
server.

Test cases to cover:

| Case | Expected |
|---|---|
| Clean repo on the expected branch | No error, `branchMatches = true`, `dirty = false` |
| `branch --show-current` fails, `symbolic-ref` works | Branch still detected |
| Both fail, `rev-parse --abbrev-ref` works | Branch still detected |
| Branch probes cannot identify a branch (or report `HEAD`) | `detached = true`, `branch = ''` |
| `rev-parse HEAD` fails | `error` is set; branch is not reported as empty without explanation |
| Fetch fails | Local state preserved; `error` mentions the remote |
| Remote is 3 commits ahead | `available = true`, `behind = 3`, commit + subject populated |
| Tracked file modified | `dirty = true` |
| Only `.env` modified | `dirty = false` |
| Untracked file present | `dirty = false` (untracked are excluded) |
| Remote URL contains `user:token@` | Displayed as `***@`, token absent |
| Auth failure | Error includes credential/deploy-key remedy |
| SSH key refused | Error includes deploy-key remedy |
| Host key unknown | Error includes `known_hosts` remedy |
| Saved credential exists | Command starts with `-c credential.helper=` and `store --file=…` |
| No saved credential | Command is exactly `[git, ...args]` |
| `ls-remote` output | Branches parsed, sorted, no `refs/heads/` prefix |
| `ls-remote` fails | Throws with a remedy |
| Chosen branch overrides config | `expectedBranch` and `branchMatches` use the choice |
| Process exit code | Comes from `proc_get_status()`, including signal handling |
| Real repository | Reads the actual branch without a fake (skip if Git is unavailable) |

### 16.2 Settings tests

- Missing file → configured default.
- Saved branch → remembered.
- Saved branch wins over config default.
- Branch list de-duplicated and sorted.
- Saving the branch keeps the loaded list.
- Corrupt JSON → defaults.
- Invalid stored branch → ignored.
- Invalid names refused: empty, space, leading `-`, `..`, `@{`, trailing `/`,
  `.lock`, `:`, `~`, backslash, `//`.
- Valid names accepted: `main`, `develop`, `release/1.2`,
  `feature/github-pat-entry`, `v0.9.0-rc.1`.

### 16.3 Feature tests

- Guest is redirected to sign-in.
- Signed-in operator sees the page.
- Page shows commit/branch/remote/local-edit labels.
- Broken Git shows a Git error, not a branch-mismatch warning.
- Check with broken Git flashes an error.
- Save credential → page shows username, never the token.
- Invalid credential → refused, nothing saved.
- Remove credential → file gone.
- Guest cannot save a credential.
- Branch panel renders; saving a valid branch stores it; invalid is refused.
- Guest cannot change the branch.
- CSRF failure is refused (add this if the framework test harness supports it).
- Apply with a bad phrase does not call the service (mock/spy).
- Apply throttles after 3 attempts.
- Apply success/failure audits the right action and result.

### 16.4 Manual staging checklist

Do this on a throwaway clone, never first on production:

1. Make a commit on the remote. **Check** reports one commit behind.
2. **Apply** succeeds. The working tree is at the new commit. The audit row says
   success.
3. Commit a pending migration to the remote and push. Apply again; the pull
   brings the file in and the migration runs.
4. Modify a tracked file. Apply is refused. Restore the file.
5. Check out a different branch. Apply is refused.
6. Detach HEAD (`git checkout <sha>`). Apply is refused; the page says detached.
7. Point the remote at a bad URL. Check reports a remote error; the page still
   shows local state.
8. Remove the deploy key/token. Check reports an auth error with a remedy.
9. Make the backup directory unwritable. Apply refuses before pulling.
10. Make a migration fail. Apply reports "code updated, migrations failed";
    confirm the code is at the new commit and the backup exists.
11. Open the page with no credential saved and SSH working. The page does not
    imply an error.
12. Try to fetch `writable/credentials/git-https` over HTTP. It must be denied.

### 16.5 What not to test in production

- Do not test a failing migration on production.
- Do not test a backup restore over the live database.
- Do not deliberately make the tree dirty on production; use staging.

---

## 17. Troubleshooting

| Symptom | Likely cause | Fix |
|---|---|---|
| "git could not be started" | Binary missing or `proc_open` disabled | Set the absolute `gitBinary`; enable `proc_open`; test as the web user. |
| "The local Git repository could not be read" | Not a Git checkout, bad ownership, corrupt `.git`, or Git not allowed for the user | Run `git status` as the web user; fix ownership/`safe.directory`. |
| "The remote could not be reached: could not read Username" | Private HTTPS remote with no credential | Save a token in the portal or install a deploy key. |
| "Authentication failed" with a saved credential | Token expired, revoked, wrong username, wrong scopes | Replace the token; confirm Contents: Read-only access to the repo. |
| "Permission denied (publickey)" | Deploy key not added, wrong key, or SSH run as another user | Add the public key; check `sudo -u <webuser> ssh -T git@github.com`. |
| "Host key verification failed" | `known_hosts` missing the host key | `ssh-keyscan github.com >> ~/.ssh/known_hosts` as the web user. |
| "terminal prompts disabled" | Git needs interactive auth | Configure non-interactive auth; do not remove `GIT_TERMINAL_PROMPT=0`. |
| "detected dubious ownership" | Repo owned by a different user | Fix ownership or add a narrowly scoped `safe.directory`. |
| Update refused: detached HEAD | Checkout is on a commit, not a branch | `git checkout <branch>`. |
| Update refused: wrong branch | Followed branch ≠ checkout | Check out the followed branch or change the setting. |
| Update refused: local changes | Tracked file modified on the server | Commit the change upstream or discard it deliberately. |
| "Could not create a database backup" | Backup dir unwritable, disk full, bad `mysqldump` path | Fix permissions/path/disk; nothing changed. |
| "The pull failed …" | Diverged history, conflicting untracked file, network drop | Read the Git error; reconcile manually; the backup is available. |
| "Code updated … but migrations failed" | Migration error | Fix and run migrations manually; see §15.4. |
| Page shows old code after a successful update | PHP opcache or application cache | Reload PHP-FPM, enable timestamp validation, or clear the app cache. |
| Update hangs | Git waiting for a prompt, a huge fetch, or a long migration | Check the timeout; confirm `GIT_TERMINAL_PROMPT=0`; test from the shell and check `max_execution_time`. |
| "Another update is already running" | Another request holds the lock, or a stale process | Wait; confirm no Git process; the OS releases the lock when the process exits. |
| Second click seems ignored | Lock + redirect; page reloaded before the first finished | Wait for the first result; do not retry blindly. |
| History empty after an attempt | Audit write failed or filter mismatch | Check the application log; confirm `action = self_update`. |
| Remote URL shows `***@` | Redaction working | Expected. Do not put tokens in the URL. |
| Token panel still says "Saved" after provider revocation | The file exists; the page does not validate the token | Click **Check for updates** to test; replace or remove it. |
| Branch list is empty | Remote unreachable or no branches | Load branches again; check the remote. The text input still works. |
| "That is not a valid Git branch name" | Name fails the validator | Use the exact remote branch name, e.g. `release/1.2`. |

---

## 18. Known limitations and sensible extensions

These are properties of the reference implementation, stated so a new team does
not assume more than it provides.

### 18.1 Limitations

1. **No code rollback.** A failed update leaves the new code in place. Rollback
   is a manual Git operation.
2. **No dependency or asset build.** Composer/npm are not run. If a release
   needs new dependencies, this page is not enough.
3. **No maintenance mode.** Users may see errors while migrations run.
4. **No zero-downtime deployment.** The working tree changes in place.
5. **Single server.** No coordination across nodes.
6. **No progress reporting.** The request blocks until the pull and migrations
   finish. A large update or a slow migration may hit the proxy or PHP
   `max_execution_time`; the per-command Git timeout does not cover migrations.
7. **60 seconds per Git command.** A large fetch/pull or a slow network may
   exceed it. The timeout is a constant in the reference.
8. **Backups are database-only.** Uploaded files and other disk state are not
   backed up.
9. **Only `.env` is preserved, and it is restored verbatim.** New configuration
   keys introduced by a release must be added by hand. Extend the preserved list
   for other production-only tracked files.
10. **The audit history reads the newest 200 audit rows and then filters.**
    A busy migration console can push old update attempts out of the panel. The
    rows still exist in the table.
11. **Checks are not rate-limited or audited.** Only apply, branch, and
    credential actions are.
12. **The branch validator is a conservative subset of Git's rules.** It does
    not implement every `git check-ref-format` edge case. If you need exact
    parity, call `git check-ref-format --branch <name>` as the final authority.
13. **No signed-commit or tag verification.** The feature trusts the remote
    branch over TLS/SSH.
14. **Local Git hooks can run on pull.** The remote cannot add them, but a local
    compromise can. Review hooks on the server.
15. **The credential file is protected by filesystem permissions, not
    encryption.** A root compromise reads it. Prefer a deploy key or a secret
    manager where available.
16. **The page is server-rendered and synchronous.** No job queue, no resume.
17. **No application cache clear.** If the app caches config, routes, or views,
    an update can leave stale cache entries. Clear them as a post-update step.
18. **The backup file name is not surfaced by the HTTP layer.** The service
    returns it, but the controller only flashes the message and audits the new
    commit. An operator must list `writable/backups/` to find the dump. A port
    should persist and display the backup name.
19. **A failed pull is not guaranteed to leave the tree untouched.** Git usually
    aborts a fast-forward cleanly, but a write/permission failure can leave a
    partially updated tree. The reference message says "the code was not
    changed"; verify `git status` and `git rev-parse HEAD` before retrying.

### 18.2 Sensible extensions

Prioritize by operational value:

1. **Maintenance mode around apply.** Enable it before the pull, disable it in
   `finally`. If migrations fail, leave it on and tell the operator.
2. **Post-update health check.** Request a local health endpoint; if it fails,
   show a prominent warning and keep the backup name visible.
3. **Configurable timeout and command output cap.** Useful for larger repos.
4. **Retry migrations when already up to date.** Add a separate action or an
   explicit "run migrations" checkbox.
5. **Dedicated audit columns** (`from_commit`, `to_commit`, `backup_file`,
   `migration_result`) instead of overloading migration fields.
6. **Structured audit history** with filters and pagination, not a 200-row scan.
7. **Pre-update and post-update notifications** (email/Slack) with commit range.
8. **Signed tag or commit verification** before applying, if the repository
   policy supports it.
9. **Two-person approval** for production updates, via a second confirmation or
   an approval record.
10. **Multi-server orchestration** via a deployment service, not by copying this
    page to every node.
11. **Backup verification** (restore into a scratch database on a schedule), not
    just a non-empty file check.
12. **Automatic pruning** is already present in the reference for database
    backups; add it for any new artifact.

---

## 19. Acceptance checklist

### Functional

- [ ] The page loads with the current commit, branch, remote, and dirty state.
- [ ] The page load does not contact the remote.
- [ ] Check reports the correct ahead count and latest commit subject.
- [ ] Check reports "up to date" correctly.
- [ ] Apply refuses a detached HEAD, wrong branch, dirty tree, and Git error.
- [ ] Apply takes a backup before changing files.
- [ ] Apply pulls only fast-forward.
- [ ] Apply preserves the production configuration.
- [ ] Apply runs pending migrations and reports their result.
- [ ] "Already up to date" does not create a backup or pull.
- [ ] The chosen branch persists across requests and deploys.
- [ ] Load branches populates the selector from the remote.
- [ ] The credential can be saved, replaced, and removed.
- [ ] The token is never rendered back.
- [ ] History shows apply attempts with result and message.

### Security

- [ ] Guests are redirected; non-admins are refused by the server.
- [ ] CSRF is enforced on every POST.
- [ ] The confirmation phrase is checked with a constant-time comparison.
- [ ] Apply is rate-limited per account.
- [ ] Credential writes are rate-limited per account.
- [ ] Git is invoked without a shell; request data cannot alter the command.
- [ ] The remote, binary, and branch source are not request-controlled.
- [ ] Branch names are validated.
- [ ] Credentials are outside the repository and database, `0600`/`0700`.
- [ ] Direct HTTP access to the credential directory is denied.
- [ ] Remote URLs are redacted in output.
- [ ] Errors shown to the browser are safe; details go to logs.
- [ ] Audit rows are append-only and include failures.
- [ ] Only one update can run at a time.
- [ ] Git cannot prompt; commands time out.

### Operational

- [ ] The web user can fetch, pull, back up, and migrate from a shell.
- [ ] The deploy key/token is read-only.
- [ ] A backup restore has been tested on a scratch database.
- [ ] A staging update has been applied end to end.
- [ ] Every refusal path has been exercised on staging.
- [ ] The operator runbook is documented and reachable.
- [ ] Logs are monitored for `Self-update`/migration errors.
- [ ] The opcache/PHP-FPM restart story is documented.
- [ ] `.gitignore` excludes settings, credentials, and backups.
- [ ] The repository branch is protected and force-push is disabled.

### Documentation

- [ ] The new team knows which file is production configuration.
- [ ] The rollback procedure is written down and tested.
- [ ] The credential rotation procedure is written down.
- [ ] The feature's non-goals are explicit (no Composer, no zero downtime).

---

## 20. Glossary

| Term | Meaning |
|---|---|
| **Fast-forward** | A pull that moves the branch pointer forward without creating a merge commit. It is refused when local and remote histories have diverged. |
| **Detached HEAD** | A checkout at a specific commit rather than on a branch. Updates are refused because there is no branch to advance. |
| **Tracked file** | A file Git knows about. Local edits to tracked files block an update. |
| **Untracked file** | A file Git does not know about (`.env`, uploads, logs). It does not block an update. |
| **Remote-tracking ref** | The local record of a remote branch, e.g. `origin/main`, updated by `git fetch`. |
| **Preserved file** | A production file (`.env` in the reference) that is snapshotted and restored around a pull. |
| **Apply** | The full operation: re-check, backup, preserve config, pull, migrate, audit. |
| **Check** | Fetch and compare only; no working-tree change. |
| **Audit row** | An append-only record of an action, its actor, result, and message. |
| **Deploy key** | An SSH key granted read (or read/write) access to one repository. Read-only is preferred. |
| **Fine-grained token** | A GitHub personal access token scoped to specific repositories and permissions. |
| **Lock** | An OS-level exclusive file lock that prevents overlapping updates. |
| **Partial failure** | The code pull succeeded but migrations failed. The application is on the new code; the schema may be incomplete. |

---

## Appendix A — Result contracts

### A.1 `status()` result

```php
[
    'available'      => false,
    'branch'         => 'main',
    'expectedBranch' => 'main',
    'branchMatches'  => true,
    'detached'       => false,
    'commit'         => 'abc1234',
    'remoteCommit'   => '',
    'remoteUrl'      => 'https://***@github.com/owner/repo.git',
    'behind'         => 0,
    'dirty'          => false,
    'latestSubject'  => '',
    'error'          => null,
]
```

### A.2 `apply()` result

Success, no change:

```php
[
    'success' => true,
    'message' => 'Already up to date.',
    'from'    => 'abc1234',
    'to'      => 'abc1234',
]
```

Success, updated:

```php
[
    'success'    => true,
    'message'    => 'Updated from abc1234 to def5678.',
    'from'       => 'abc1234',
    'to'         => 'def5678',
    'backup'     => 'miso-backup-2026-11-04_103000.sql',
    'migrations' => [
        'success'  => true,
        'migrated' => ['2026-11-04-100000_AddFoo'],
        'errors'   => [],
        'batch'    => 7,
        'message'  => '1 migration(s) applied in batch 7.',
    ],
]
```

Refusal:

```php
[
    'success' => false,
    'message' => 'Update refused: tracked files have local changes on the server. Commit or discard them first, then try again.',
]
```

Partial failure:

```php
[
    'success'    => false,
    'message'    => 'Code updated to def5678, but migrations failed: ...',
    'from'       => 'abc1234',
    'to'         => 'def5678',
    'backup'     => 'miso-backup-2026-11-04_103000.sql',
    'migrations' => [
        'success'  => false,
        'migrated' => [],
        'errors'   => ['2026-11-04-100000_AddFoo.php' => 'Duplicate column name ...'],
        'batch'    => 7,
        'message'  => 'Stopped at 2026-11-04-100000_AddFoo.php: ...',
    ],
]
```

### A.3 `remoteBranches()` result

```php
['develop', 'main', 'release/1.2']
```

---

## Appendix B — Minimum file checklist for a new app

```
config/deploy.php                         # git binary, remote, branch, timeout
app/Services/SelfUpdateService.php        # core engine
app/Services/UpdateSettingsService.php    # branch choice + cached list
app/Services/GitCredentialService.php     # credential file + git args
app/Services/DbBackupService.php          # database dump (or use existing)
app/Controllers/Admin/UpdatesController.php
app/Views/admin/updates/index.php
app/Database/Migrations/*_CreateDeploymentAudit.php
routes/web.php                            # protected admin group
writable/update-settings.json             # created at runtime, git-ignored
writable/credentials/git-https            # created at runtime, 0600, git-ignored
writable/cache/self-update.lock           # created at runtime
writable/backups/                         # created at runtime, git-ignored
tests/Unit/SelfUpdateServiceTest.php
tests/Feature/UpdatesPageTest.php
```

---

## Appendix C — Quick decision table: should you build this?

| Situation | Recommendation |
|---|---|
| One server, Git checkout, small team, manual deploys | Good fit. Build it. |
| One server, Git checkout, strict change control | Good fit, but add two-person approval and a maintenance mode. |
| Multiple servers | Do not build per-server updates. Use a deployment pipeline. |
| Immutable containers | Do not build. Build a new image. |
| Shared hosting without Git/SSH/`proc_open` | Do not build. Use the host's release mechanism or manual upload. |
| App requires Composer/npm after every pull | Build only if you also implement dependency installation with its own safety. Otherwise use CI. |
| Database is not backed up reliably | Fix backups first. The update button must not be the first backup mechanism. |
| No admin role separation | Add one before exposing this page. |
| Tracked files are edited directly on production | Stop that practice first; the dirty-tree gate will otherwise block every update. |

---

*End of document.*
