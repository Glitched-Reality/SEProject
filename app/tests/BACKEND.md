# Backend deployment and verification

## Prerequisites

PHP 8.2+ with Laravel's required extensions, PDO MySQL for deployment, Composer,
and an existing MySQL/MariaDB database containing the native schema are required.
The standalone integration script additionally needs PDO SQLite and mbstring.
Do not run the SQLite fixture against a real database; the script forces an
isolated in-memory connection and does not load an environment file.

Use the owner's already imported native database. Do not re-import SQL into a
populated database. The application never imports, repairs, creates or alters
tables via HTTP. All participating tables must use InnoDB for atomic writes.

This backend targets the pasted native schema, specifically:

- tasks has primary key (task_id, project_id).
- link_tasks_statuses has task_id, status_id and the four created/modified
	fields, with NO project_id. The checked-in SQL may differ; it is not the
	authoritative deployment definition for this backend.
- link_tasks_users_roles_teams has primary key (task_link_num, task_id,
	project_id), nullable user_id/role_id/team_id and created/modified fields.
- audit_log has primary key (time_logged, user_id), second-resolution datetime
	time_logged, and audit_reason referencing enum_audit_reasons.
- link_audit_log_all already exists with primary key (audit_link_num,
	time_logged, creator_user_id), a composite foreign key to audit_log
	(time_logged, user_id), reference_type (default 0), and nullable user_id,
	project_id, task_id, comment_id, status_id, team_id, role_id, permission_num.

The backend does not change enum_scopes, but authorization requires the exact
seeds 1 global and 2 project. Other known seeds are 0 undefined, 3 task, 4 team,
5 user and 6 comment.
No sample statuses or accounts are seeded. Plaintext placeholder passwords
cannot authenticate; an administrator must repair them out of band.

## Permission catalog

The target database and its actual schema cannot be inferred from the checked-in
SQL. The catalog SQL has not been applied to the target database. Have the
database owner identify the target, verify the native tables and columns above
and below against that database, and take and verify a restorable backup first.
Do not delete tables or re-import schema to make this work.

The application does not run [permission_catalog.sql](../database/permission_catalog.sql)
automatically. It contains no DDL: it conditionally inserts missing names into
`enum_list_permissions`, leaving existing entries alone. It is idempotent when
its preconditions hold, but allocates IDs using `MAX(enum_id)` and MySQL user
variables, not the application's advisory lock. Stop application and external
writers and keep them stopped throughout preflight, execution and verification;
do not run it concurrently with any catalog writes.

From the repository root, connect using a local MySQL client. Substitute the
actual host, port and user; `--password` prompts interactively. Do not put the
password in the command line or an environment variable.

```text
mysql --host=127.0.0.1 --port=3306 --user=YOUR_USER --password
```

At the MySQL prompt select the verified database, replacing the placeholder with
its actual name, then run these read-only checks:

```sql
USE `YOUR_DATABASE`;
SELECT DATABASE() AS selected_database;
SELECT enum_id, name FROM enum_scopes WHERE name IN ('global', 'project') ORDER BY enum_id;
SELECT enum_id, name FROM enum_permission_flags WHERE name IN ('none', 'read', 'write') ORDER BY enum_id;
SELECT enum_id, scope, name FROM enum_list_permissions
WHERE name IN ('system.users', 'system.roles', 'system.teams', 'system.projects', 'system.audit',
			   'project.projects', 'project.tasks', 'project.teams', 'project.roles')
ORDER BY name, enum_id;
SELECT COALESCE(MAX(enum_id), 0) AS max_permission_id FROM enum_list_permissions;
```

Confirm the selected database is the intended one; each of `global` and
`project` must exist exactly once with IDs 1 and 2 respectively, and each flag
named `none`, `read` and `write` must exist exactly once. Names must match
exactly, including case. Existing permission names must occur at most once and
have scope 1 for `system.*` or 2 for `project.*`. The maximum permission ID must
be at most 2147483638. Resolve any discrepancy with the database owner before
continuing; the script does not repair prerequisites or ambiguous entries.

Still in that same client session, from the repository root, run:

```text
source app/database/permission_catalog.sql
```

Check that the script reports `catalog_preflight_passed = 1`; a result of 0
means it skips the insert and the catalog is not ready. Check for SQL errors,
then rerun the permission-name SELECT above and verify all nine names occur
exactly once with their expected scopes before restarting writers. A successful
catalog insert creates no roles or grants: a superuser must configure roles and
assign them to users or teams. Validate behavior against a disposable MySQL
database first, and do not assume SQLite results prove MySQL compatibility.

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
php artisan route:list --path=api
php artisan serve --host=127.0.0.1 --port=8000
```

Do not run migrate:fresh, db:wipe, or reset commands on an imported database.
The historical 2026_12_01_000001_add_workspace_backend migration is a tombstone:
both up and down are empty. No migration is required for this backend change.
Already existing supplemental tables and their data are left untouched and are
never queried. Running Laravel's migration command on a database without its
own migration history can create framework metadata; do not do that when no
new tables are permitted.

## HTTP contract

All API routes run through Laravel's web middleware, including sessions and
CSRF. Start with GET /api/workspace, retain the response cookies, and send its
csrfToken in X-CSRF-TOKEN on writes. Use Accept: application/json and
Content-Type: application/json. Setup, login, and logout return a fresh token;
replace the client's previous token after each. APIs return JSON errors, not
login redirects. A missing CSRF token returns 419 before authorization; an
anonymous write with a valid token returns 401. Authenticated non-superusers
are allowed only operations covered by their current permissions; denied actions
return 403. Setup is limited to 3 attempts/minute/IP, login to 5.

GET /api/workspace is the only public data endpoint. Anonymous responses include
installation state, workspace name, CSRF token and empty private arrays. Setup
is allowed only if the database contains no row with is_superuser=1, regardless
of settings or session state. Plaintext or malformed placeholder superusers
block setup but cannot log in. An authorized administrator must restore such
an existing account's valid bcrypt/Argon password hash through an out-of-band
administrative process; do not delete accounts to bypass installation checks.

POST /api/setup takes name, email, password and password_confirmation only.
Unknown setup fields, including a legacy workspace field, are ignored and never
persisted. The workspace display name always comes from APP_NAME, before and
after setup. Passwords require 12+ characters and at most 72 bytes
(bcrypt's limit); first and last names each fit the native 100-character fields.
POST /api/login takes email and password. POST /api/logout requires an
authenticated session, not a superuser session.

## Authorization and management

The server checks current database permissions on protected requests; hiding a
client control is not the security boundary. Superusers have write access to
all recognized codes. For other users, direct roles and roles linked through
team membership combine by highest level: `none` < `read` < `write`, and write
also permits read. A seeded `enum_permission_flags.name` of `write` therefore
grants both, not write-only. Other flag names, including `enabled` and
`disabled`, grant nothing. Invalid or ambiguous required catalog entries fail
closed for non-superusers.

`enum_list_permissions.name` identifies these capabilities:

| Scope | Codes |
| --- | --- |
| System | `system.users`, `system.roles`, `system.teams`, `system.projects`, `system.audit` |
| Project | `project.projects`, `project.tasks`, `project.teams`, `project.roles` |

Native global roles use scope 1 and null project_id; they can grant system
capabilities and project capabilities across all projects. The creation API also
accepts `system` and `all-projects` as restricted global role choices. A native
project role uses scope 2 with one project_id and can grant only `project.*`
capabilities for that project. A full non-superuser capability grant consists
of a global role with all nine codes set to `write`, assigned directly or via
team membership. It does not confer superuser-only privileges.

- `POST /api/users` requires `system.users` write and creates a non-superuser
	with a hashed password; requests cannot set superuser status. Role assignment
	is separately subject to delegation checks. `PUT /api/users/{user}/roles`
	requires `system.users` write, and only a superuser may edit a superuser's
	roles. Existing and requested roles must both be delegable.
- `GET /api/roles` requires `system.roles` read. Creating or editing a global
	role requires `system.roles` write; a project role requires `project.projects`
	read and `project.roles` write for that project. Role updates also check the
	existing role's permissions. Non-superusers may create, edit or assign only
	roles whose permissions do not exceed their own effective level in the same
	scope; global delegation requires global grants, not just per-project grants.
	Invalid, unknown or ambiguous role permissions cannot be delegated.
- `POST /api/teams` and `PUT /api/teams/{team}` require `system.teams` write,
	plus `system.users` and `system.roles` read. Creating a team with roles or
	editing a team with existing or requested roles additionally requires a
	superuser, even for an apparently unrelated edit: changing membership can
	indirectly grant or revoke all team roles. Role-free teams can be managed by
	suitably authorized non-superusers. Membership grants linked team roles and
	changes take effect on subsequent requests.
- Project creation requires `system.projects` write. A project is visible with
	`project.projects` read; its tasks and applicable statuses additionally need
	`project.tasks` read. Task writes require project visibility and
	`project.tasks` write. User details and direct assignees require `system.users`
	read. Project-scoped role details require `system.roles`, `project.projects`
	and `project.roles` read. Team data requires `system.teams`, `system.users`
	and `system.roles` read; task team details also require `project.teams` read.
- Audit data requires `system.audit` read and `system.users` read. Superusers
	can see historical events including those without links. For non-superusers,
	only events with references entirely within task-visible projects and without
	user, role, team, comment, status or permission references are returned;
	events without references are excluded.

POST /api/projects takes name, description, deadline and returns {id} with 201.
POST /api/projects/{project}/tasks takes name, description, deadline,
assigneeIds (an array of distinct existing numeric user IDs, [] for none),
optional teamIds (distinct existing numeric team IDs) and
statusId (an existing applicable numeric status ID or null), returning
{id: "projectId:taskId"} with 201. PUT /api/projects/{project}/tasks/{task} takes
the same task fields, returning {ok:true}. Both assigneeIds and statusId must
be present. PATCH the same URL with /status and {statusId} to change only
status. Task URL parameters use the raw native task ID, not the composite
response ID. Both keys scope every task lookup and content/assignment mutation.
Descriptions and names are limited to 255 characters; deadlines are required
and strictly Y-m-d. Legacy priority, status and assigneeId task-write fields
are prohibited, not translated into invented metadata. No password fields are
serialized. A status is applicable when its project_id is null or matches the
task project. Scope names are descriptive metadata, not an additional filter.

GET /api/workspace returns installed, csrfToken, workspace, user, projects,
tasks, users, roles, teams, activity, statuses and system/per-project
capabilities. Anonymous responses have null user and
empty arrays, including statuses. Authenticated status options have
{id, name, projectId, scope}; projectId is null or a string and scope is the
native enum name (null if unresolved). Clients filter options by projectId.
IDs are serialized as strings; numeric IDs or numeric strings are accepted on
writes. Task fields are:

```json
{
	"id": "81:8",
	"projectId": "81",
	"name": "Review",
	"description": "",
	"deadline": "2026-12-21",
	"status": "Queued",
	"statusId": "10",
	"statusAmbiguous": false,
	"assigneeIds": ["20", "21"],
	"assignee": "Existing Member, Test Admin",
	"teamIds": [],
	"linkedAssignments": []
}
```

There is no priority, assigneeId or backend completion flag. Unassigned status
is statusId:null, status:"", statusAmbiguous:false. No status is invented when
the status table is empty. For completion displays the client may use only an
exact case-insensitive name match to "Completed", not a hardcoded status ID.
linkedAssignments contains preserved role/team or mixed links as
{id, userId, roleId, role, teamId, team}, with nullable IDs/names. assigneeIds
contains only standalone direct-user links; assignee displays all explicitly
linked users, including mixed links. It does not expand team/role membership.

## Persistence choices

Core users, projects and tasks are the source of truth and are read/written
directly through the query builder. All API writes and their durable activity
entries share a transaction. The first user's audit foreign keys reference its
own allocated ID in its insert. Authentication rotates session IDs and CSRF;
logout invalidates the session. Authorization queries current database state
on every protected request.

Every write, including setup/login/logout, uses WorkspaceStore::transaction.
On MySQL/MariaDB it acquires GET_LOCK with a database-qualified hashed name
(63 characters, timeout 10 seconds) on the same connection used for the
transaction and releases it in finally after commit/rollback. Nested wrappers
or preexisting transactions are rejected so a lock cannot release before the
outer commit. Lock contention
returns 409. No lock/settings/sequence table is needed. Native IDs and enum/link
numbers allocate max+1 only inside that locked transaction; integer exhaustion
returns 409. IDs from failed transactions can be reused. SQLite writes are
accepted only with the explicit in-process integration-fixture binding and are
not a production locking substitute. Setup rechecks superusers under the lock.
All backend instances must share the same database and advisory-lock naming.
Concurrent external writers must also follow this lock; otherwise run them
offline. The lock does not serialize arbitrary external SQL. Use a single
primary database connection for the backend; do not route audit reads to a
lagging replica. The allocator never reads or modifies existing sequence data.

Native status links cannot distinguish repeated task IDs across projects.
Repeated IDs, multiple status links or a foreign-project/unresolved linked
status yield statusAmbiguous:true, statusId:null and status:"". PATCH status
returns 409 for these tasks, including requests to clear status. PUT with
statusId:null preserves ambiguous links while allowing content/assignee edits;
PUT with non-null statusId returns 409. An administrator must resolve native
ambiguity out of band. Valid unique tasks may set/clear their single status.
Unchanged status/assignment links keep their creation metadata.

assigneeIds replaces only standalone user links (non-null user_id and null
role_id/team_id) for the exact task/project pair, when the actor can read users.
Standalone teamIds replace only team-only links when the actor has user, role
and team visibility and `project.teams` write. Nonempty assignments without
their required visibility are rejected; empty hidden assignment arrays preserve
existing links. Role/mixed links and unrecognized empty links are never deleted
or rewritten. Multiple direct users are supported; team/role membership is not
expanded into individual task assignees. Project member labels include the
creator and visible direct task users, not a separately stored project
membership; colors alternate deterministically because the native schema has
no color.

Activity reads native audit_log, including historical events with no links.
One action writes one audit_log row plus a native link referencing its actual
user or project/task. Enum reasons use stable labels such as workspace.setup,
session.login, session.logout, project.created, task.created, task.updated,
task.status. Reference types use users/projects/tasks. Enum rows are reused by
name or appended above the existing maximum; existing enum IDs/names are never
overwritten and arbitrary details/JSON are never stored as reasons.

Production audit times come from CURRENT_TIMESTAMP on that same database
connection. Configure the database session timezone to match the application's
timezone (UTC by default). Only the SQLite fixture uses its frozen Carbon clock.
The native audit primary key permits only one event per actor per second.
Another event in that same second returns 409 with "Another action was recorded
this second. Please retry." and rolls back ALL mutation/audit/enum/link writes.
No future timestamps, sleeps, event merging or synthetic history are used.
Clients must retain form values and allow retry after the second changes. This
also applies to login/logout; a failed logout leaves its session authenticated.

Activity entries contain id (time_logged|user_id), at (ISO timestamp), user,
project, action, details and references. All links belonging to the composite
event key are aggregated. Display names/details derive from current linked
records, not immutable text snapshots. references contains type,
referenceTypeId and the nullable native *_id/permission_num fields as strings.
No historical task project is guessed when its reference lacks project_id.

## Integration checks

Run the Laravel suite from app:

```powershell
php tests/backend-integration.php
```

No PHPUnit package is needed. The script boots the real Laravel HTTP kernel,
keeps CSRF enabled, uses encrypted session cookies, creates a minimal faithful
SQLite fixture for native core/enum/link/audit tables, and invokes the no-op
migration in both directions. The fixture has no supplemental workspace tables
and no project_id on status links. SQLite cannot enforce a foreign key to the
non-unique task_id alone, so that one native status-link FK is not reproduced;
status/assignment/audit composite foreign keys are otherwise exercised.
It checks native persistence, ID allocation above imported values, setup
lockout and hashing, malformed credentials, CSRF rotation, validation, task
composite isolation, status applicability/ambiguity, multiple direct assignees,
mixed-link preservation, enum-seed preservation, historical audit serialization,
role and team grants, delegation limits, visibility, permission revocation,
throttling, injected native audit-reference failure
rollback, same-second conflict rollback, preserved routes and inert migration.
It uses temporary session files, bypasses cached config/routes, does not load
the deployment environment file, and never opens a deployment database.

SQLite cannot prove MySQL import compatibility or interprocess locking. Before
deployment, use a disposable imported MySQL database and two independent cookie
jars: fetch a CSRF token in each, submit valid setup concurrently, and verify
exactly one 200, one 409, and one superuser. Repeat parallel project/task creates
under authenticated sessions and confirm distinct native IDs and matching audit
rows. Different actors can write in the same second; the same actor may receive
409 by design and should retry without losing form values. Include preexisting
duplicate task IDs in different projects, multiple status links, mixed role/team
assignments and historical audit rows with several/no references. Verify the
catalog preflight and repeat the script on a disposable database, confirm the
nine names and scopes are unchanged on the second run, and exercise direct and
team grants, scoped visibility, delegation limits and revocation. Confirm
GET_LOCK releases after success, validation failure and audit failure. Back up
and compare existing supplemental tables before/after; none may change.

Run the integration script with the required PHP extensions and installed
Composer dependencies. Grammar/static checks are not substitutes for
HTTP, database or concurrency tests.