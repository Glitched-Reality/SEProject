# Multi Project Manager

Project Documentation Goes Here for How to Use.

Things to make to get started

HTML files which PHP will change
PHP files to get data from database, make the HTML for client, handles sessions
SQL file to store all the database queries which the PHP can make, and make design of database
CPP files to handle daily and weekly tasks like generating reports

James handles some HTML, all SQL Queries, and the CPP files
Andy handles the PHP, using the SQL Queries, calling the CPP files, and editing the HTML to be usable
Dewey handles the documentation, HTML, and outward design of the website

## Test Environment
A database and web server is ready but needs content still. - Andy

## Database-Backed Workspace

The interface follows the HTML mockups and uses the original blue stylesheet.
Setup, login, projects, tasks, assignments, statuses, and activity use Laravel
JSON endpoints and the configured MySQL database. Sample projects and browser
storage have been removed. This first backend release allows superusers only;
project roles and team permission enforcement are not implemented yet.

1. Install PHP 8.2+, Composer and PDO MySQL, then run `./app/install.ps1 install`
	on Windows (or `./app/install.sh install` on Linux).
2. Set `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` in the
	application's local `.env`. Never commit credentials.
3. Use the existing native database, including `link_audit_log_all`, native
	assignment links and native status links. Do not re-import into a populated
	database. The legacy admin seed is not suitable for first-run setup because
	it uses a plaintext password and omits required audit fields.
4. Run `php artisan config:clear` from `app`. No workspace migration is required:
	the historical migration now does nothing. No tables are created, dropped,
	or altered by this update; any previous supplemental data is left untouched.
5. Run `./app/install.ps1 start` (or `./app/install.sh start`) from the repository
	root and open http://127.0.0.1:8000. Complete the wizard to create the first
	superuser. If a superuser already exists, sign in with that account instead.

Passwords are hashed, sessions and CSRF tokens rotate on authentication, and setup
is locked once a superuser exists. Use HTTPS with secure cookies in production.
Legacy plaintext passwords cannot authenticate; an existing administrator must
restore a valid password hash out of band. Do not delete accounts to bypass setup.

Users, projects, and tasks are persisted directly. Statuses come from `statuses`
and `link_tasks_statuses`; multiple direct users are assigned through
`link_tasks_users_roles_teams`. Existing role/team/mixed links remain read-only
and are preserved. Activity reads and writes `audit_log`, `link_audit_log_all`,
and their enum tables, including existing history. New audit reason/reference
labels are appended as needed without overwriting existing enum IDs.

No `workspace_*` table is queried or written. Set the display name using
`APP_NAME`; the schema has no workspace-name field. Priority controls have been
removed because there is no priority field. Configure actual statuses in the
database; the application does not seed a hardcoded status list. A status named
`Completed` (case-insensitive exact match) counts as complete in dashboard totals.

The native status link has no project key. Repeated task IDs or multiple status
links are shown as ambiguous, and status mutations are blocked rather than
changing another task's links. Other task edits can preserve those links.
The audit key allows one action per actor per second: a second action returns
409, rolls back, and leaves form values available to retry. New IDs allocate
under a MySQL/MariaDB advisory lock, without a sequence table. External writers
must use the same lock or run offline.

See [backend setup and verification](app/tests/BACKEND.md) for deployment details,
schema choices, existing-account recovery requirements, and integration checks.

```sh
node --test app/tests/workspace-client.test.mjs
npx --yes --package=node@22 node --test app/tests/schema.test.mjs
```

The client tests mock HTTP, and the schema test uses isolated SQLite. Neither
replaces testing against your MySQL server. With PHP dependencies and PDO SQLite
installed, run `php tests/backend-integration.php` from `app` for the isolated
Laravel integration suite.

The old `node app/preview.mjs` command still serves static files only. It cannot
connect to MySQL or run Laravel and now shows a backend-required message instead
of pretending to save data. Use the PHP server for the working application.

## Laravel Commands

Install PHP 8.2 or newer and Composer, including Laravel's required PHP extensions and `pdo_mysql` when using MySQL. From the repository root on Linux or Ubuntu:

```sh
chmod +x app/install.sh
./app/install.sh install
./app/install.sh update
./app/install.sh start
./app/install.sh status
./app/install.sh stop
```

On Windows, use PowerShell:

```powershell
./app/install.ps1 install
./app/install.ps1 update
./app/install.ps1 start
./app/install.ps1 status
./app/install.ps1 stop
```

`install` runs Composer using the lock file when available, creates `app/.env` if missing, and generates an application key only when empty. `update` updates dependencies within the Composer version constraints. Configure database credentials in `app/.env`; do not commit it. The scripts also accept the previous `--update` (Linux) and `-Update` (PowerShell) options.

`start` launches PHP's development server in the background at http://127.0.0.1:8000. `status` and `stop` only manage the server started by the corresponding script. Output is written to `app/storage/logs`; check it if the server cannot start, including when port 8000 is already in use. This server is for local development, not production.