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

The interface uses Laravel JSON endpoints and the configured MySQL database for
setup, login, users, roles, teams, projects, tasks, assignments, statuses and
activity. Authenticated non-superusers can use the capabilities granted to
them; authorization is enforced on the server for each request.

1. Install PHP 8.2+, Composer and PDO MySQL, then run `./app/install.ps1 install`
	on Windows (or `./app/install.sh install` on Linux).
2. Set `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` in the
	application's local `.env`. Never commit credentials.
3. Use the existing native database, including `link_audit_log_all`, native
	assignment links and native status links. Do not re-import into a populated
	database. The legacy admin seed is not suitable for first-run setup because
	it uses a plaintext password and omits required audit fields.
4. Review and manually apply the permission catalog as described in
	[backend setup and verification](app/tests/BACKEND.md#permission-catalog).
	The target database schema cannot be inferred from this repository, and the
	SQL has not been applied to the target database. Verify it and back it up first.
5. Run `php artisan config:clear` from `app`. No workspace migration is required:
	the historical migration now does nothing. No tables are created, dropped,
	or altered by this update; any previous supplemental data is left untouched.
6. Run `./app/install.ps1 start` (or `./app/install.sh start`) from the repository
	root and open http://127.0.0.1:8000. Complete the wizard to create the first
	superuser. If a superuser already exists, sign in with that account instead.

Passwords are hashed, sessions and CSRF tokens rotate on authentication, and setup
is locked once a superuser exists. Use HTTPS with secure cookies in production.
Legacy plaintext passwords cannot authenticate; an existing administrator must
restore a valid password hash out of band. Do not delete accounts to bypass setup.

**Permissions.** Roles assigned directly or through team membership combine
using the highest level: `none` < `read` < `write`; `write` includes read.
The catalog codes are `system.users`, `system.roles`, `system.teams`,
`system.projects`, `system.audit`, `project.projects`, `project.tasks`,
`project.teams`, and `project.roles`. System and all-project roles use native
global scope; a project role applies only to its single project. Superusers have
full access. A non-superuser needs a global role with `write` for all nine codes
to receive full capability grants across the system and all projects, but still
cannot perform superuser-only actions. The seeded flag named `write` means both
read and write; other flag names grant nothing. Missing or ambiguous catalog
entries fail closed for non-superusers.

Creating users requires `system.users` write and creates non-superusers only.
Role creation, editing and assignment require authority for the role's scope;
non-superusers cannot delegate permissions above their own effective level at
that scope. Creating a team with roles, or editing a team that has or will have
roles, is superuser-only: changing membership can indirectly grant those roles.
Role-free team management requires `system.teams` write and `system.users` and
`system.roles` read. Project visibility requires `project.projects` read, and
task visibility additionally requires `project.tasks` read. Team and role
details have additional visibility requirements. Audit access requires
`system.audit` read and `system.users` read, with further filtering for
non-superusers. See the backend guide for the full rules.

Users, projects, teams, roles and tasks are persisted in native tables. Direct
task users and standalone team assignments can be edited with the necessary
permissions; existing role and mixed links are read-only and preserved. Team
membership grants team roles, but assignments do not expand team members into
individual task assignees. Project member labels derive from the creator and
visible direct task assignees, not a separate project membership table. Activity
uses the native audit tables and enum labels without overwriting existing IDs.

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