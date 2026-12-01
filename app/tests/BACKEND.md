# Backend deployment and verification

## Prerequisites

PHP 8.2+ with Laravel's required extensions, PDO MySQL for deployment, Composer,
and an existing MySQL database containing the provided core schema are required.
The standalone integration script additionally needs PDO SQLite and mbstring.
Do not run the SQLite fixture against a real database; the script forces an
isolated in-memory connection and does not load an environment file.

Import private/dbsetupWithLinkTables.sql using your database administration tool
before migrating. For a new, empty database, this MySQL client command runs from
the app directory (replace YOUR_DB_USER and YOUR_DATABASE; enter the password
directly at the client prompt):

```powershell
mysql --host=127.0.0.1 --port=3306 --user=YOUR_DB_USER --password YOUR_DATABASE --execute="source ../private/dbsetupWithLinkTables.sql"
```

Do not re-import into an already populated database. The application never
imports or repairs that schema via HTTP.
The migration fails with an import instruction if users, projects, or tasks is
missing. Back up the database before any migration. Core tables must use InnoDB
for transactional writes and row locks.

The supplied link_tasks_statuses definition now includes project_id in its primary
and foreign keys to match tasks(task_id, project_id). This corrects fresh imports;
the migration does not alter existing link tables. Do not ignore import errors or
disable foreign-key checks. The backend requires intact core tables and their
constraints. Do not run private/requiredDBInsert.sql for a fresh workspace: its
legacy default-admin insert omits required audit fields and uses a plaintext
placeholder password. The backend does not depend on these enum seeds.

## Bootstrap

Run these commands from the repository's app directory, once PHP and Composer
are installed. Supply your own environment values locally; no credentials are
included in this document.

```powershell
composer install
```

Configure the deployment environment (or the application's local environment
file) with APP_NAME, APP_ENV, APP_DEBUG=false, APP_URL, DB_CONNECTION=mysql,
DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD. For production HTTPS,
set SESSION_SECURE_COOKIE=true. The web document root must be app/public.
Do not regenerate an existing production APP_KEY. Only if APP_KEY is absent:

```powershell
php artisan key:generate
```

If no local environment file is used, generate the key without writing one,
then put its value in your deployment's secret configuration:

```powershell
php artisan key:generate --show
```

Ensure storage/framework/sessions, storage/framework/cache/data,
storage/framework/views, storage/logs and bootstrap/cache exist and are writable
by the PHP process. Then run:

```powershell
php artisan config:clear
php artisan migrate --force
php artisan route:list --path=api
php artisan serve --host=127.0.0.1 --port=8000
```

Do not run migrate:fresh, db:wipe, or reset commands on an imported database.
Rollback removes only the four supplemental workspace tables and their data,
not users, projects, tasks, or any of the original link tables.

## HTTP contract

All API routes run through Laravel's web middleware, including sessions and
CSRF. Start with GET /api/workspace, retain the response cookies, and send its
csrfToken in X-CSRF-TOKEN on writes. Use Accept: application/json and
Content-Type: application/json. Setup, login, and logout return a fresh token;
replace the client's previous token after each. APIs return JSON errors, not
login redirects. A missing CSRF token returns 419 before authorization; an
anonymous write with a valid token returns 401. A demoted/non-superuser session
returns 403. Setup is limited to 3 attempts/minute/IP, login to 5.

GET /api/workspace is the only public data endpoint. Anonymous responses include
installation state, workspace name, CSRF token and empty private arrays. Setup
is allowed only if the database contains no row with is_superuser=1, regardless
of settings or session state. Plaintext or malformed placeholder superusers
block setup but cannot log in. An authorized administrator must restore such
an existing account's valid bcrypt/Argon password hash through an out-of-band
administrative process; do not delete accounts to bypass installation checks.

POST /api/setup takes workspace, name, email, password and
password_confirmation. Passwords require 12+ characters and at most 72 bytes
(bcrypt's limit); first and last names each fit the native 100-character fields.
POST /api/login takes email and password. POST /api/logout requires a current
superuser session. This release intentionally supports superusers only.

POST /api/projects takes name, description, deadline and returns {id} with 201.
POST /api/projects/{project}/tasks takes name, description, deadline,
assigneeId (null or an existing numeric user ID), priority and status, returning
{id: "projectId:taskId"} with 201. PUT /api/projects/{project}/tasks/{task} takes
the same task fields, returning {ok:true}. PATCH the same URL with /status and
{status} to change only status. Task URL parameters use the raw native task ID,
not the composite response ID. Both keys scope every task lookup and mutation.
Descriptions and names are limited to 255 characters; deadlines are required
and strictly Y-m-d. Priorities are Low, Medium, High; statuses are Not Started,
In Progress, Completed. No password fields are serialized.

## Persistence choices

Core users, projects and tasks are the source of truth and are read/written
directly through the query builder. All API writes and their durable activity
entries share a transaction. The first user's audit foreign keys reference its
own allocated ID in its insert. Authentication rotates session IDs and CSRF;
logout invalidates the session. Authorization queries current database state
on every protected request.

workspace_settings contains singleton id=1 and a nullable workspace name. Its
row is locked first in every write transaction, including setup, which rechecks
superusers under that lock. An update acquires SQLite's write lock as well as
MySQL's row lock. ID sequences are locked under that same serialization point,
seeded/reconciled against each native table's maximum ID, and rolled back with
failed writes. Existing IDs and native core definitions are not changed.
All backend instances must share the same database. Concurrent external writers
must also follow this allocation lock; unrelated SQL imports/writers cannot be
made collision-free by an application-only allocator and should run offline.

workspace_task_details references the complete (task_id, project_id) key and
stores canonical status, priority, and nullable assignee_id. Native status
links cannot disambiguate identical task IDs across projects, so they are not
read, rewritten, or guessed. Imported tasks without supplemental metadata load
as Not Started, Medium, unassigned. No migration backfills invented statuses.
Native roles, teams, links and audit_log remain untouched. Project members in
this release are the project's real creator and explicitly assigned task users;
colors alternate deterministically (the native schema has no color column).
workspace_activity stores persistent actor/project foreign keys, action,
details, timestamp, and an auto-increment activity ID. Actor/project display
names reflect their current native rows. Historical native audit_log entries
are not synthesized into workspace activity.

## Integration checks

Run the client tests from the repository root:

```powershell
node --test app/tests/workspace-client.test.mjs
npx --yes --package=node@22 node --test app/tests/schema.test.mjs
```

The latter checks only the actual task-status link-table SQL against minimal
SQLite fixture tables; it is not a full MySQL schema/import test.

Run the Laravel suite from app:

```powershell
php tests/backend-integration.php
```

No PHPUnit package is needed. The script boots the real Laravel HTTP kernel,
keeps CSRF enabled, uses encrypted session cookies, creates a minimal faithful
SQLite fixture for the three core tables, and applies the actual migration.
It checks native persistence, ID allocation above imported values, setup
lockout and hashing, malformed credentials, CSRF rotation, validation, task
composite isolation, permission revocation, throttling, transactional audit
failure rollback, preserved routes and non-destructive migration rollback.
It uses temporary session files, bypasses cached config/routes, does not load
the deployment environment file, and never opens a deployment database.

SQLite cannot prove MySQL import compatibility or interprocess locking. Before
deployment, use a disposable imported MySQL database and two independent cookie
jars: fetch a CSRF token in each, submit valid setup concurrently, and verify
exactly one 200, one 409, and one superuser. Repeat parallel project/task creates
under authenticated sessions and confirm distinct native IDs and matching audit
rows. Include preexisting duplicate task IDs in different projects. Preserve
the settings singleton; deleting it breaks the serialization contract.

PHP, Composer, MySQL and Docker were not available on PATH during implementation.
The integration script and migration therefore require runtime verification
in a PHP-enabled environment; editor/static checks are not runtime tests.