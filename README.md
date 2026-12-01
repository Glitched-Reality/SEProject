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
Setup, login, projects, tasks, assignments, priorities, and activity now use Laravel
JSON endpoints and the configured MySQL database. Sample projects and browser
storage have been removed. This first backend release allows superusers only;
project roles and team permission enforcement are not implemented yet.

1. Install PHP 8.2+, Composer and PDO MySQL, then run `./app/install.ps1 install`
	on Windows (or `./app/install.sh install` on Linux).
2. Set `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` in the
	application's local `.env`. Never commit credentials.
3. For an empty database only, import `private/dbsetupWithLinkTables.sql` with
	your database administration tool. Do not re-import into an existing database.
	Do not import `private/requiredDBInsert.sql`: its legacy default admin prevents
	first-run setup and is not a valid login. This backend does not need that seed.
4. Back up existing data, then run `php artisan config:clear` and
	`php artisan migrate --force` from `app`. The migration adds four supplemental
	workspace tables without replacing the core schema or inserting sample data.
5. Run `./app/install.ps1 start` (or `./app/install.sh start`) from the repository
	root and open http://127.0.0.1:8000. Complete the wizard to create the first
	superuser. If a superuser already exists, sign in with that account instead.

Passwords are hashed, sessions and CSRF tokens rotate on authentication, and setup
is locked once a superuser exists. Use HTTPS with secure cookies in production.
Legacy plaintext passwords cannot authenticate; an existing administrator must
restore a valid password hash out of band. Do not delete accounts to bypass setup.

Native users, projects, and tasks are persisted directly. The supplemental task
table holds status, priority, and assignee because the native schema cannot yet
represent these unambiguously. Existing task-status and assignment links are not
imported or guessed; tasks without supplemental metadata appear as Not Started,
Medium, and unassigned. Workspace activity is durable but does not import the old
audit log. The task-status foreign key in the supplied SQL was corrected for new
imports; existing databases are not silently altered.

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