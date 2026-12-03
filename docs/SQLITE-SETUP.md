# Running TechBorrow on SQLite

TechBorrow normally uses MySQL. For a server without MySQL, it can run on a single SQLite database file instead. The web app, the mobile REST API, Swagger UI and the admin scripts all work in both modes.

**MySQL stays the default.** Nothing changes until `config/database.local.php` contains `'driver' => 'sqlite'`. Your XAMPP/MySQL setup keeps working exactly as before.

## Requirements

- PHP 8.0+ with the **pdo_sqlite** extension (bundled with PHP and usually enabled; check with `php -m` or `extension_loaded('pdo_sqlite')`).
- The web server user can **write** to the database file **and its folder** (SQLite creates `-wal` / `-shm` files next to it).

## Setup (new, empty database)

```bash
cd /path/to/techborrow

# 1. Choose SQLite
cp config/database.local.php.sqlite.example config/database.local.php
#    edit 'path' if needed (see "Where to put the file" below)

# 2. Create the empty database (all tables, including api_tokens)
php scripts/init-sqlite.php

# 3. Create your admin account
php scripts/create-admin.php

# 4. Make the file and folder writable by the web server (Linux example)
chown www-data:www-data database database/techborrow.sqlite
chmod 770 database && chmod 660 database/techborrow.sqlite
```

On Windows/XAMPP use `C:\xampp\php\php.exe` instead of `php`.
In Git Bash, write paths with `/` (for example `php scripts/init-sqlite.php`).

`init-sqlite.php` never overwrites an existing file. `--demo` adds the demo accounts, for test databases only.

### Where to put the file

| Option | `'path'` | Notes |
|---|---|---|
| **Recommended**: outside the web root | `/home/youruser/techborrow-data/techborrow.sqlite` | Cannot be downloaded through the website on any web server |
| Inside the project (default) | `database/techborrow.sqlite` | Apache: protected by `database/.htaccess` (`Require all denied`). **Nginx ignores `.htaccess`**: add `location ~ ^/(config\|database\|scripts\|api/(config\|helpers\|middleware))/ { deny all; }` |

Anyone who can download the `.sqlite` file has every password hash and record, so check the protection after deploying: `https://your-site/database/techborrow.sqlite` must return 403 or 404.

## How it works

| Part | File |
|---|---|
| Driver switch: `getDbConnection()` returns a SQLite connection when `'driver' => 'sqlite'` | `config/database.php` (only change to an existing web file; the MySQL code path is untouched) |
| Compatibility layer: translates each MySQL query to SQLite before it runs | `config/sqlite.php` |
| SQLite schema (same tables, columns and rules as MySQL) | `database/techborrow_sqlite.sql` |
| Create the database | `scripts/init-sqlite.php` |
| Check every query in the project against SQLite | `scripts/check-sqlite-queries.php` |

Translated automatically, so the existing queries don't need rewriting:

| MySQL | SQLite |
|---|---|
| `"text"` string literals | `'text'` |
| `NOW()`, `CURDATE()`, `NOW() ± INTERVAL n UNIT` | `datetime('now','localtime')`, `date(...)`, `datetime('now','localtime','±n units')` |
| `SELECT … FOR UPDATE` | `SELECT …` (SQLite locks the whole file during a write) |
| `GROUP_CONCAT([DISTINCT] x [ORDER BY y] [SEPARATOR s])` | built-in aggregate `TB_GROUP_CONCAT` with the same result |
| `GREATEST`, `LEAST`, `CONCAT`, `DATE_FORMAT`, `YEAR`, `MONTH`, `DAY` | PHP functions with MySQL behavior (e.g. `CONCAT` with a NULL returns NULL) |
| Dates sent as `2026-12-08T08:00` (web forms, API) | stored as `2026-12-08 08:00:00`, like a MySQL `DATETIME` |
| `ENUM`, case-insensitive text, `ON UPDATE CURRENT_TIMESTAMP`, foreign keys | `CHECK` constraints, `COLLATE NOCASE`, triggers, `PRAGMA foreign_keys = ON` |

A query that uses a MySQL feature the layer doesn't know (e.g. `DATE_ADD`, `ON DUPLICATE KEY`) fails with a clear `SQLite compatibility: …` error instead of returning wrong data.

## When you change or add SQL

```bash
php scripts/check-sqlite-queries.php
# Checked 159 SQL statements against SQLite 3.x.  All queries are valid on SQLite.
```

Rules that keep queries working on both databases:
- Use `NOW()` and `NOW() + INTERVAL n HOUR|DAY|MINUTE` for time arithmetic, not `DATE_ADD` / `TIMESTAMPDIFF`.
- Always use bound parameters for values; don't build SQL with user text.
- For `LIKE` with escaping, use `ESCAPE '!'`, not a backslash, because the backslash means different things in MySQL and SQLite.

## Test results (4 Dec 2026, PHP 8.3, SQLite 3.45.1)

| Test | Result |
|---|---|
| Static check: all 159 SQL statements in the project prepared against the SQLite schema | **159/159** |
| API + web end-to-end suite (`docs/api-e2e-test.js`; includes the admin approve → release → return web flow) | **102/102** |
| Expired-token check | **1/1** |
| Web crawl: every admin and instructor page, equipment sorting (all 12 combinations), reports weekly/monthly/filters/CSV, equipment create/update/archive/delete with photo upload, categories, maintenance, user suspend/reactivate, announcements, public student request with portrait upload, web registration/login/profile/request forms | **84/84** (run twice) |
| PHP warnings/errors logged during all runs | **0** |
| `create-admin.php` (create with `--password-stdin`, `--promote`) and API login as the new admin | passed |
| Data checks: date format, monthly grouping, `GROUP_CONCAT` order and separator, `updated_at` trigger, foreign keys, case-insensitive unique email | passed |

These ran on PHP's built-in server in a test environment. Before going live, smoke-test on your own server (sign in, submit, approve, release and return one request).

## Limitations

- **Concurrency:** SQLite allows one writer at a time; others wait up to 5 seconds (`busy_timeout`). That's fine for a school equipment system with dozens of users, but not for very busy sites.
- **Timezone:** dates use the server's local time (`datetime('now','localtime')`). Set PHP's `date.timezone` to the same zone as the server, because some pages also use PHP's `date()`.
- **No automatic data copy from MySQL.** Starting with an empty database was the agreed approach.
- **Backups:** copy the `.sqlite` file (plus `-wal` if present) while the site is idle, or use `sqlite3 techborrow.sqlite ".backup backup.sqlite"`.
