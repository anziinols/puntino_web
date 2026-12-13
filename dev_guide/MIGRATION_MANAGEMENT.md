# Migration Management (Dakoii) — Technical Documentation

> **Miso adoption note (2026-11-02).** This document describes the GoVPS/Dakoii reference implementation. Miso adopts the feature with the adaptations in `Miso_Technical_Design.md` §18 and milestone M7 in `Miso_Milestones.md`: `/admin/migrations` routes, a DB-checked `users.role = admin`, vanilla ES modules instead of Bootstrap/jQuery, `X-CSRF-TOKEN` instead of form-field CSRF, one batch per run, an advisory lock, a ULID `migration_audit` table, version + class lookups, backup retention and typed confirmation for every destructive action. Where this document and the Miso technical design differ, the Miso design wins.

This document describes the web-based **Database Migration Management** feature in the Dakoii (system administration) area of GoVPS. It explains how the feature is built, how each piece talks to the others, and what you need to replicate it in another CodeIgniter 4 application.

It is written so an engineer who has never seen the codebase can rebuild the feature end to end.

---

## 1. Purpose

The feature lets a system administrator, from a browser, to:

- See every migration file in `app/Database/Migrations/` and whether it has been applied.
- Run all pending migrations ("Migrate Latest").
- Run or roll back a single migration.
- Roll back to a batch number, or roll back everything and re-run ("Refresh").
- Read the source of any migration file.
- Create and download a full SQL backup of the database before risky changes.

It deliberately does **not** use CodeIgniter's built-in `php spark migrate` runner. It implements its own runner (`MigrationRunner`) so it can report per-file progress and errors to a browser. Both mechanisms share the same `migrations` tracking table, so migrations applied from the CLI show up in the web UI and vice versa.

---

## 2. Architecture overview

```
Browser (Bootstrap 5 + jQuery)
   │  AJAX (GET/POST, form-encoded, CSRF token in body)
   ▼
DakoiiMigrationController         ← admin check, input validation, JSON envelope, audit log
   │
   ├── MigrationRunner            ← file discovery, status, up/down execution, batch bookkeeping
   │      ├── reads/writes `migrations` table (CI4 table)
   │      └── includes migration files from app/Database/Migrations/
   │
   └── DbBackupService            ← mysqldump, or pure-PHP fallback; writes writable/backups/
```

Supporting pieces:

| Piece | Role |
|---|---|
| `App\Database\SafeMigration` | Abstract base class for migrations. Idempotent, schema-checking helpers. |
| `dakoii/migrations/*` routes | Explicit routes inside the protected `dakoii` route group. |
| `dakoii_migrations_index.php` | Dashboard: counts cards, migrations table, modals, all AJAX logic. |
| `dakoii_migrations_view.php` | Detail page for one migration: metadata, source code, rollback button. |
| `dakoii_menu_helper.php` | Adds the "Migrations" entry to the Dakoii sidebar. |

---

## 3. Files involved

| File | Purpose |
|---|---|
| `app/Controllers/DakoiiMigrationController.php` | HTTP endpoints. Thin layer: auth check, validation, call runner, wrap result in JSON, log action. |
| `app/Libraries/MigrationRunner.php` | Core engine. All discovery, status, execution, rollback logic. |
| `app/Services/DbBackupService.php` | Creates and resolves SQL backup files. |
| `app/Database/SafeMigration.php` | Base class for idempotent migrations (`safeAddColumn`, `safeRenameColumn`, etc.). |
| `app/Database/Migrations/*.php` | The migration files themselves. Naming convention below. |
| `app/Views/dakoii/dakoii_migrations_index.php` | Management UI. |
| `app/Views/dakoii/dakoii_migrations_view.php` | Per-migration detail UI. |
| `app/Config/Routes.php` | Lines ~210–224 (inside the `dakoii` group that starts ~line 99). |
| `app/Config/Migrations.php` | CI4 config. Sets the tracking table to `migrations`. |
| `app/Helpers/dakoii_menu_helper.php` | Sidebar link (`label: Migrations`, `url: dakoii/migrations`, `key: migrations`). |
| `.gitignore` | Ignores `writable/backups/` and `backups/` so dumps never reach git. |

Runtime-created directory: `writable/backups/` (created on first backup).

---

## 4. Data model

### 4.1 The `migrations` table

This is the standard CodeIgniter 4 migrations tracking table. Its name comes from `app/Config/Migrations.php` (`$table = 'migrations'`). The web runner relies on these columns:

| Column | Type (CI4 default) | Meaning |
|---|---|---|
| `version` | VARCHAR(255) | Timestamp prefix from the file name, e.g. `2026-10-25-010000`. |
| `class` | VARCHAR(255) | Fully qualified class name, e.g. `App\Database\Migrations\AddPhotoRemovalToEmployees`. |
| `group` | VARCHAR(255) | Migration group. The web runner always writes `default`. |
| `namespace` | VARCHAR(255) | Namespace. The web runner always writes `App`. |
| `time` | INT | Unix timestamp when the migration was applied. |
| `batch` | INT | Batch number used for batch rollbacks. |

The table is **not** created by this feature. If it does not exist, `getAppliedMigrations()` returns an empty array, so every file shows as pending. Running `php spark migrate` once creates it through CodeIgniter's own runner.

> **Miso note:** this is a framework-owned table. It has no application `id`, and Miso does not add a ULID or auto-increment primary key to it. ULIDs apply to application tables (`users`, `products`, `migration_audit`).

### 4.2 Migration files

Location: `app/Database/Migrations/`
Name format:

```
YYYY-MM-DD-HHMMSS_ClassName.php      (preferred, e.g. 2026-10-25-010000_AddPhotoRemovalToEmployees.php)
YYYYMMDDHHMMSS_ClassName.php         (also recognised, e.g. 20260225120001_Something.php)
```

- The **version** is the timestamp portion. It is extracted by regex:
  - `^(\d{4}-\d{2}-\d{2}-\d{6})`, then `^(\d{14})`.
- The **class** is the rest of the file name after the timestamp and underscore.
- The file must declare `namespace App\Database\Migrations;` and a class with the same name, which extends `CodeIgniter\Database\Migration` or `App\Database\SafeMigration`.
- Each class must implement `up()` and `down()`.

Example:

```php
<?php

namespace App\Database\Migrations;

use App\Database\SafeMigration;

class AddPhotoRemovalToEmployees extends SafeMigration
{
    public function up()
    {
        $this->safeAddColumn('employees', 'photo_removed_reason', 'TEXT NULL AFTER photo_path');
        $this->safeAddColumn('employees', 'photo_removed_at', 'DATETIME NULL AFTER photo_removed_reason');
    }

    public function down()
    {
        $this->safeDropColumn('employees', 'photo_removed_at');
        $this->safeDropColumn('employees', 'photo_removed_reason');
    }
}
```

### 4.3 `SafeMigration` base class

`App\Database\SafeMigration` extends CI4's `Migration` and adds guarded schema helpers. Each helper inspects the live schema first, so a migration is safe to run against a database where someone already made part of the change by hand.

| Helper | Runs only when | Otherwise |
|---|---|---|
| `safeAddColumn($table, $col, $def)` | table exists **and** column does not | no-op |
| `safeDropColumn($table, $col)` | table **and** column exist | no-op |
| `safeModifyColumn($table, $col, $def)` | table **and** column exist | no-op |
| `safeRenameColumn($table, $old, $new, $def)` | table exists, old column exists, **new column does not** | no-op (never drops anything) |

Replicate this class when you want migrations to be re-runnable on hand-maintained databases.

---

## 5. Routes

All routes are explicit (CI4 auto-routing is disabled in this project). They sit in the protected `dakoii` group, which uses the `auth` filter.

```php
// Inside $routes->group('dakoii', ['filter' => 'auth'], ...)

// Read-only
$routes->get('migrations', 'DakoiiMigrationController::index');
$routes->get('migrations/list', 'DakoiiMigrationController::list');
$routes->get('migrations/status', 'DakoiiMigrationController::status');
$routes->get('migrations/view/(:any)', 'DakoiiMigrationController::view/$1');
$routes->get('migrations/file-content/(:any)', 'DakoiiMigrationController::getFileContent/$1');
$routes->get('migrations/download/(:any)', 'DakoiiMigrationController::download/$1');

// Write operations
$routes->post('migrations/backup', 'DakoiiMigrationController::backup');
$routes->post('migrations/migrate', 'DakoiiMigrationController::migrate');
$routes->post('migrations/rollback', 'DakoiiMigrationController::rollback');
$routes->post('migrations/refresh', 'DakoiiMigrationController::refresh');
$routes->post('migrations/rollback-single', 'DakoiiMigrationController::rollbackSingle');
$routes->post('migrations/migrate-single', 'DakoiiMigrationController::migrateSingle');
```

| Method | URL | Parameters | Effect |
|---|---|---|---|
| GET | `dakoii/migrations` | — | Renders the management page. |
| GET | `dakoii/migrations/list` | — | JSON list of every migration file with status. |
| GET | `dakoii/migrations/status` | — | JSON summary counts. |
| GET | `dakoii/migrations/view/{version}` | — | Renders the detail page for one version. |
| GET | `dakoii/migrations/file-content/{version}` | `?class=` (optional) | JSON with syntax-highlighted source. |
| GET | `dakoii/migrations/download/{file}` | — | Streams a backup file. |
| POST | `dakoii/migrations/backup` | CSRF | Creates a SQL dump. |
| POST | `dakoii/migrations/migrate` | CSRF | Runs all pending migrations. |
| POST | `dakoii/migrations/rollback` | `batch` (int ≥ 0), CSRF | Rolls back every migration with batch number greater than `batch`. `0` = everything. |
| POST | `dakoii/migrations/refresh` | CSRF | Rolls back everything, then migrates everything. |
| POST | `dakoii/migrations/migrate-single` | `version`, `class` (optional), CSRF | Runs one pending migration. |
| POST | `dakoii/migrations/rollback-single` | `version`, `class` (optional), CSRF | Rolls back one applied migration. |

---

## 6. Controller: `DakoiiMigrationController`

### 6.1 Access control

```php
private function checkAdminAccess(): bool
{
    if (!$this->session->get('logged_in') || $this->session->get('role') !== 'admin') {
        return false;
    }
    return true;
}
```

Every method calls this first:

- JSON endpoints return HTTP **403** `{"status":"error","message":"Unauthorized access"}`.
- Page endpoints redirect to `dakoii/dashboard` (or `dakoii/migrations`) with a flash error.

> **Note for replication:** this check is a plain role comparison. It does not use the project's RBAC helpers (`can_create()` / `can_update()` / `can_delete()`). If your app has a permission matrix, consider gating on a dedicated permission such as `migrations.manage`.

### 6.2 Response envelope

Every JSON response has the same shape:

```json
{ "status": "success" | "error", "message": "…", "data": { … } }
```

Errors use HTTP status codes:

| Code | When |
|---|---|
| 400 | Missing or invalid `version`/`batch`. |
| 403 | Caller is not an admin. |
| 404 | Migration file not found (file-content endpoint). |
| 500 | Runner failed, or a migration failed mid-run. The body includes `data.errors`. |

The controller uses its own `migrationJsonSuccess()` and `migrationJsonError()` helpers. They are `protected` and named differently from `BaseController::jsonSuccess()` to avoid clashing with the base class.

### 6.3 Methods

| Method | Behaviour |
|---|---|
| `index()` | Renders the list page with title `Database Migrations`. |
| `list()` | Calls `getAllMigrations()`. |
| `status()` | Calls `getStatus()`. |
| `view($version)` | Finds the entry in `getAllMigrations()` by version, then renders the detail page. |
| `getFileContent($version)` | Calls `getFileContent($version, $class)`. |
| `migrate()` | Calls `migrate()`. On success logs `migrate`. On failure returns 500 with `errors`. |
| `rollback()` | Validates `batch` (`is_numeric` and ≥ 0), calls `rollback((int)$batch)`. |
| `refresh()` | Calls `refresh()`. |
| `migrateSingle()` | Requires `version`. Calls `migrateSingle($version, $class)`. |
| `rollbackSingle()` | Requires `version`. Calls `rollbackSingle($version, $class)`. |
| `backup()` | Calls `DbBackupService::backup()`. Returns `file`, `size`, `size_human`, `method`, `download_url`. Catches `\Throwable` and returns a generic message, so details stay in the log. |
| `download($file)` | Resolves via `DbBackupService::resolveFile()`. Throws 404 if invalid. |

Every write action calls `logMigrationAction()`. It writes one `log_message('info', 'Migration action: {json}')` line containing `action`, `user_id`, `username`, `timestamp`, `result`, plus any extra fields. There is no database audit table.

---

## 7. Engine: `MigrationRunner`

Constructed with:

- `$this->db` = `\Config\Database::connect()`
- `$this->migrationPath` = `APPPATH . 'Database/Migrations/'`

### 7.1 Discovery

`getMigrationFiles()` lists `*.php` files in the migrations directory (no recursion).

`getAllMigrations()` builds the complete picture:

1. Loads applied rows from `migrations` and indexes them by key `version|ShortClassName`.
2. For each file: parses version and class, looks up the matching row, and emits an entry.
3. Sorts newest first (version desc, then class desc).

Each entry:

```json
{
  "version": "2026-10-25-010000",
  "class": "AddPhotoRemovalToEmployees",
  "file": "2026-10-25-010000_AddPhotoRemovalToEmployees.php",
  "file_missing": false,
  "group": "default",
  "namespace": "App",
  "time": 1761350400,
  "batch": 42,
  "status": "applied",
  "applied_at": "2026-10-25 01:00:00"
}
```

Notes:

- The match key is **version + short class name**. Two files may share a version, so version alone is not unique.
- Rows in `migrations` with no matching file are **excluded** from the list.
- `file_missing` is always `false` in practice because of that exclusion. It is kept for UI compatibility.

### 7.2 Status

`getStatus()` returns:

```json
{
  "current_version": "2026-10-25-010000",
  "latest_batch": 42,
  "total_migrations": 65,
  "applied_count": 60,
  "pending_count": 5,
  "is_up_to_date": false
}
```

`current_version` is the version of the most recent row (highest batch, then highest version). It is `"0"` when nothing has been applied.

### 7.3 Running migrations up

`migrate()`:

1. `getPendingMigrations()`: files with no matching row, sorted oldest first.
2. For each pending file, in order:
   - `runMigrationUp($file)`:
     1. `require_once $file`.
     2. Builds `App\Database\Migrations\{ClassName}`. Fails if the class does not exist.
     3. `new $class()->up()`.
     4. `getNextBatch()`, then inserts a row into `migrations`.
   - On the first failure, **stops** and records the error.
3. Returns `{success, migrated[], errors[], current_version, message}`.

Stop-on-first-error is intentional. It prevents running later migrations that may depend on the failed one.

### 7.4 Running migrations down

`rollback(int $batch)`:

1. Selects rows where `batch > $batch`, ordered by `batch DESC, version DESC`. Passing `0` selects everything.
2. For each row, `runMigrationDown($row)`:
   1. Finds the file by version + short class. Fails if missing.
   2. `require_once`, instantiates the class, calls `down()`.
   3. Deletes the row from `migrations` (matched by version and full class).
3. Stops on the first error.

`refresh()` is `rollback(0)` followed by `migrate()`.

`rollbackSingle($version, $class)` looks up the row by version (and class prefix if given), then calls `runMigrationDown()`.

`migrateSingle($version, $class)` looks for a matching pending file, then calls `runMigrationUp()`.

### 7.5 Batch behaviour (read this before replicating)

In the current implementation, `runMigrationUp()` calls `getNextBatch()` **for every file**. So one "Migrate Latest" run that applies five migrations creates five batch numbers (N+1 … N+5), not one.

Consequences:

- A batch rollback to the previous batch undoes only the most recent single migration, not the whole run.
- "Rollback to batch N" means "roll back everything numbered above N", which is per-file in practice.

If you want one batch per run, compute the batch number once at the start of `migrate()` and pass it into `runMigrationUp()`.

### 7.6 File content

`getFileContent($version, $class)` returns:

```php
[
  'success' => true,
  'file'    => '/abs/path/.../2026-10-25-010000_AddPhotoRemovalToEmployees.php',
  'content' => highlight_string($source, true),   // HTML, not plain text
  'class'   => 'AddPhotoRemovalToEmployees',
  'version' => '2026-10-25-010000',
]
```

The content is HTML from `highlight_string()`, so the view inserts it unescaped. This is safe only because the source is trusted admin-controlled PHP. Do not reuse this pattern for untrusted content.

### 7.7 Transactions and failure modes

- No migration is wrapped in a transaction. MySQL DDL statements auto-commit anyway, so a failure part-way through `up()` can leave the schema partly changed. The `migrations` row is inserted only after `up()` succeeds, so the tracking table then disagrees with the schema.
- There is no lock. Two admins running migrations at the same moment can race on batch numbers and double-apply files.
- `migrate()` and `rollback()` do not validate the schema before running. They rely on each migration being correct.

The `SafeMigration` helpers reduce the first problem for re-runs, but they are not a substitute for a backup.

---

## 8. Backups: `DbBackupService`

### 8.1 Behaviour

`backup()`:

1. Ensures `WRITEPATH/backups` exists.
2. Builds a file name: `{database}-backup-YYYY-MM-DD_HHMMSS.sql` (database name sanitised).
3. Refuses to overwrite an existing file.
4. Writes to `{name}.sql.part` first, so a failed dump never leaves a half-written `.sql`.
5. Tries `mysqldump`. If that is unavailable or fails, falls back to the PHP dumper.
6. Renames `.part` to `.sql`.
7. Returns `{file, size, size_human, method}` where `method` is `mysqldump` or `php`.

`mysqldump` details:

- Requires `proc_open` to be enabled.
- Binary path from env `BACKUP_MYSQLDUMP_PATH`, default `mysqldump`.
- Flags: `--single-transaction --skip-lock-tables --routines`.
- Password passed through the `MYSQL_PWD` environment variable, **not** the command line (keeps it out of process listings).

PHP fallback details:

- Writes `SHOW CREATE TABLE` for each table, then streams rows with `getUnbufferedRow()` so memory stays flat.
- Views are emitted as `CREATE VIEW`.
- **Does not include routines or triggers.**

### 8.2 Serving backups

`resolveFile($name)` only returns a path if all of these hold:

- The name matches `FILE_PATTERN`: `/^[A-Za-z0-9_-]+-backup-\d{4}-\d{2}-\d{2}_\d{6}\.sql$/`.
- `realpath()` resolves inside `writable/backups`.
- The file exists.

This prevents path traversal.

---

## 9. User interface

### 9.1 Management page (`dakoii_migrations_index.php`)

Layout:

- **Header** with four action buttons: Backup Database, Migrate Latest, Refresh, Rollback.
- **Four stat cards:** Applied, Pending, Current Version, Latest Batch. Filled from `/status`.
- **Table** of all migrations from `/list`. Columns: Actions, Status, File Name, Version, Batch, Applied At.
  - Applied rows show **Rollback** (red). Pending rows show **Run** (grey).
  - Rows with `file_missing` show a "File missing" badge and disable View and Run.
- **Modals:**
  - Rollback: number input for batch (default 0).
  - Refresh: user must type `REFRESH` to enable the action. This is the only typed confirmation.
  - Migration detail: loads source via `/file-content`.
  - Progress: shared by every write action. Shows a log and a result colour.

Every destructive action goes through `AdminUI.confirm()` (a shared confirm dialog), except Rollback-to-batch, which uses its own modal.

After any write, the progress modal closes after 2 seconds and the table and stats reload.

Errors: a failed list load shows a message with a **Retry** button. A failed AJAX call logs full details to the browser console (`logAjaxError`).

### 9.2 Detail page (`dakoii_migrations_view.php`)

- Metadata: file name, version, status, batch, applied time.
- Source code, syntax-highlighted, with a fullscreen toggle.
- If applied: a warning and a **Rollback This Migration** button.
- If pending: an info note pointing back to the list.

### 9.3 Request conventions the views use

- CSRF token sent as a **form field** named after `csrf_token()` with the value `csrf_hash()`. This matches the project's CSRF setup.
- Every AJAX call sets `dataType: 'json'`.
- Output escaped with `escapeHtml()` in JavaScript and `esc()` in PHP. The exception is the highlighted source, which is HTML by design.

---

## 10. Security model

| Control | Where | Notes |
|---|---|---|
| Authentication | Route group filter `auth` | Redirects to login if not logged in. |
| Authorization | `checkAdminAccess()` in controller | Session role must equal `admin`. |
| CSRF | Global `csrf` filter | Applies to all POSTs. |
| Path traversal (backups) | `DbBackupService::resolveFile()` | Strict regex plus `realpath` check. |
| Credential leakage (mysqldump) | `MYSQL_PWD` env var | Password never on the command line. |
| Error detail leakage | Backup catches `\Throwable`, returns generic message | Details go to the log only. |
| Source disclosure | Admin-only | Migration source is returned to admins; it may contain schema details. |

**Gaps to consider when porting:**

- No rate limiting on write endpoints.
- No typed confirmation for single-migration rollback or for rollback-to-batch (only for Refresh).
- No database audit table; logs go to the application log file only.
- `download()` loads the whole backup into memory with `file_get_contents()`. Use `response->download()` with a file path or a streamed response for large dumps.

---

## 11. Known limitations (current implementation)

These are behaviours of the code as it stands. Treat them as design decisions to review, not as features to copy blindly.

1. **One batch per file, not per run.** See §7.5.
2. **No transaction and no lock.** See §7.7.
3. **Version is not unique.** Two files with the same version are only distinguished by class name. `view/{version}` and `file-content/{version}` pick the first match when `class` is not supplied. The detail page calls `getFileContent($version)` without the class, so it can show the wrong file in that case. `rollbackSingle` from the detail page also sends only the version.
4. **Stop-on-first-error with no resume state.** After a failure, the operator must fix the problem and run again. The runner has no record of partial progress beyond the `migrations` table.
5. **`file_missing` is effectively unused.** Applied rows whose file has been deleted are hidden, not shown as missing.
6. **Namespace inconsistency.** Rows written by `runMigrationUp()` store `namespace = 'App'`; `getPendingMigrations()` reports `App\Database\Migrations`. Harmless, but do not compare these fields.
7. **PHP fallback backup omits routines and triggers.**
8. **Backups are not automatically pruned.** `writable/backups/` grows until someone deletes files.
9. **No automatic backup before a destructive action.** The UI only warns.

---

## 12. Replication guide

### 12.1 Prerequisites

- CodeIgniter 4 with auto-routing disabled (or be prepared to add explicit routes).
- A `migrations` tracking table (created by CI4's migration system).
- A session-based admin role. Adjust `checkAdminAccess()` to match your auth model.
- jQuery, Bootstrap 5 and Bootstrap Icons on the admin layout.
- A layout that provides `showSuccessNotification()`, `showErrorNotification()`, and `AdminUI.confirm()`, or replace these calls with your own dialogs.
- MySQL / MariaDB. The dumper and the `migrations` table logic are MySQL-oriented.

### 12.2 Steps

1. **Copy the engine classes**
   - `app/Libraries/MigrationRunner.php`
   - `app/Services/DbBackupService.php` (or drop the backup feature entirely)
   - `app/Database/SafeMigration.php`

2. **Copy the controller**
   - `app/Controllers/DakoiiMigrationController.php`
   - Change `checkAdminAccess()` to your authorization rule.
   - Change the redirect targets (`dakoii/dashboard`, `dakoii/migrations`) to your own routes.

3. **Add routes** in your protected admin group (see §5). Adjust the prefix if you do not use `dakoii/`.

4. **Copy the views**
   - `dakoii_migrations_index.php` and `dakoii_migrations_view.php`.
   - Replace `templates/dakoii_template` with your layout.
   - Replace `base_url('dakoii/migrations/...')` with your prefix.

5. **Add a menu entry** pointing to the list page, visible only to admins.

6. **Configure the tracking table** in `app/Config/Migrations.php`: `$table = 'migrations';` (default).

7. **Confirm PHP can read the migrations directory.** The runner `require_once`s files there and never writes to it.

8. **Create the backup directory** `writable/backups/` and ensure PHP can write to it. Add it to `.gitignore`.

9. **Set environment variables** if needed:
   - `BACKUP_MYSQLDUMP_PATH` — full path to `mysqldump` if it is not on `PATH`.

10. **Test with a sandbox database first:**
    - Create a pending migration. Confirm it appears as Pending.
    - Run it. Confirm the table row and the `batch`.
    - Roll it back. Confirm the row is removed.
    - Create a backup. Download it. Confirm it restores on a scratch database.
    - Try a traversal name on `download/`. Confirm 404.
    - Log in as a non-admin. Confirm every endpoint returns 403.

### 12.3 Things to change before going to production in the new app

- Implement the **one batch per run** fix (§7.5) if you want batch rollback to match what operators expect.
- Wrap each migration's `up()`/`down()` in a transaction where the engine supports it, and accept that MySQL DDL will still auto-commit.
- Add a lock (for example `GET_LOCK('migrations', 0)`) so two runs cannot overlap.
- Add typed confirmation to all destructive actions, not just Refresh.
- Store an audit row per action in a table, not only in the log file.
- Resolve version collisions. Prefer unique versions, and always pass `class` when addressing a file.
- Add backup retention, for example keep the last N files.

---

## 13. Creating a new migration (developer workflow)

1. Generate the file (CodeIgniter CLI):
   ```bash
   php spark make:migration AddFooToBar --namespace App
   ```
   Or create it manually using the naming convention in §4.2.
2. Extend `App\Database\SafeMigration` so reruns on partially-changed databases are safe.
3. Implement `up()` and `down()`. Make `down()` the exact inverse of `up()`.
4. Open **Dakoii → Migrations**. The new file appears as Pending.
5. Take a backup, then click **Run** on that row, or **Migrate Latest** for all pending files.

---

## 14. Glossary

| Term | Meaning |
|---|---|
| Migration | A PHP class with `up()` and `down()` that changes the schema. |
| Version | The timestamp part of a migration file name. Used as its ID. |
| Batch | An integer stored with each applied migration. Used for batch rollback. |
| Pending | A file with no matching row in `migrations`. |
| Applied | A file with a matching row in `migrations`. |
| Refresh | Roll back everything, then run everything. |
| SafeMigration | Base class whose helpers check the live schema before each change. |
