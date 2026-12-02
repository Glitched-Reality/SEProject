<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;

require dirname(__DIR__).'/vendor/autoload.php';

if (! extension_loaded('pdo_sqlite')) {
    fwrite(STDERR, "This integration script requires PHP pdo_sqlite.\n");
    exit(1);
}

$temporary = sys_get_temp_dir().'/workspace-backend-'.bin2hex(random_bytes(8));
mkdir($temporary, 0700, true);
foreach ([
    'APP_ENV' => 'production',
    'APP_DEBUG' => 'false',
    'APP_NAME' => 'Test Workspace',
    'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
    'APP_CONFIG_CACHE' => $temporary.'/no-config-cache.php',
    'APP_ROUTES_CACHE' => $temporary.'/no-route-cache.php',
    'DB_CONNECTION' => 'sqlite',
    'DB_DATABASE' => ':memory:',
] as $name => $value) {
    putenv($name.'='.$value);
    $_ENV[$name] = $_SERVER[$name] = $value;
}

$application = require dirname(__DIR__).'/bootstrap/app.php';
$application->loadEnvironmentFrom('__workspace_integration_no_env__');
$kernel = $application->make(Kernel::class);
$kernel->bootstrap();
$application->instance('native.fixture', true);
config([
    'session.files' => $temporary,
    'session.secure' => false,
    'cache.default' => 'array',
    'logging.default' => 'single',
    'logging.channels.single' => ['driver' => 'single', 'path' => $temporary.'/test.log', 'level' => 'error'],
]);

$checks = 0;
$exitCode = 0;
$advanceTime = true;
Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00', 'UTC'));
function check(bool $condition, string $message): void
{
    global $checks;
    if (! $condition) {
        throw new RuntimeException($message);
    }
    $checks++;
}

function api(string $method, string $uri, array $data, array &$client, ?string $token = null, string $ip = '127.0.0.1'): array
{
    global $application, $kernel, $advanceTime;
    if ($advanceTime) {
        Carbon::setTestNow(now()->addSecond());
    }
    $application->make('session')->forgetDrivers();
    $application->forgetInstance('session.store');
    Facade::clearResolvedInstance('session');
    $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => $ip];
    if ($token !== null) {
        $server['HTTP_X_CSRF_TOKEN'] = $token;
    }
    $request = Request::create($uri, $method, [], $client, [], $server, json_encode($data, JSON_THROW_ON_ERROR));
    $response = $kernel->handle($request);
    foreach ($response->headers->getCookies() as $cookie) {
        $client[$cookie->getName()] = $cookie->getValue();
    }
    $body = json_decode($response->getContent(), true) ?? [];
    $status = $response->getStatusCode();
    $kernel->terminate($request, $response);

    return [$status, $body];
}

function stamp(int $userId): array
{
    return ['created_by_id' => $userId, 'modified_by_id' => $userId, 'created_on' => '2026-01-01 00:00:00', 'modified_on' => '2026-01-01 00:00:00'];
}

try {
    $migration = require dirname(__DIR__).'/database/migrations/2026_12_01_000001_add_workspace_backend.php';
    $migration->up();
    $migration->down();
    check(Schema::getTableListing() === [], 'Historical migration must do nothing even without an imported schema.');

    Schema::create('users', function (Blueprint $table): void {
        $table->integer('user_id')->primary();
        $table->integer('is_superuser')->default(0);
        $table->string('email')->unique();
        $table->string('first_name', 100);
        $table->string('last_name', 100);
        $table->string('password')->default('passwordDefault');
        $table->dateTime('last_login')->nullable();
        $table->integer('created_by_id');
        $table->dateTime('created_on');
        $table->integer('modified_by_id');
        $table->dateTime('modified_on');
        $table->foreign('created_by_id')->references('user_id')->on('users');
        $table->foreign('modified_by_id')->references('user_id')->on('users');
    });
    foreach (['projects', 'tasks'] as $tableName) {
        Schema::create($tableName, function (Blueprint $table) use ($tableName): void {
            if ($tableName === 'projects') {
                $table->integer('project_id')->primary();
            } else {
                $table->integer('task_id');
                $table->integer('project_id');
                $table->integer('parent_id')->nullable();
                $table->primary(['task_id', 'project_id']);
                $table->foreign('project_id')->references('project_id')->on('projects');
                $table->foreign(['parent_id', 'project_id'])->references(['task_id', 'project_id'])->on('tasks');
            }
            $table->string('name');
            $table->string('description')->nullable();
            $table->dateTime('deadline');
            $table->integer('created_by_id');
            $table->dateTime('created_on');
            $table->integer('modified_by_id');
            $table->dateTime('modified_on');
            $table->foreign('created_by_id')->references('user_id')->on('users');
            $table->foreign('modified_by_id')->references('user_id')->on('users');
        });
    }
    foreach (['enum_scopes', 'enum_audit_reasons', 'enum_audit_reference_types'] as $name) {
        Schema::create($name, function (Blueprint $table): void {
            $table->integer('enum_id')->primary();
            $table->string('name');
        });
    }
    foreach (['undefined', 'global', 'project', 'task', 'team', 'user', 'comment'] as $id => $name) {
        DB::table('enum_scopes')->insert(['enum_id' => $id, 'name' => $name]);
    }
    Schema::create('enum_permission_flags', function (Blueprint $table): void {
        $table->integer('enum_id')->primary();
        $table->string('name');
    });
    Schema::create('enum_list_permissions', function (Blueprint $table): void {
        $table->integer('enum_id')->primary();
        $table->integer('scope');
        $table->string('name');
    });
    foreach (['undefined', 'disabled', 'enabled', 'none', 'read', 'write'] as $id => $name) {
        DB::table('enum_permission_flags')->insert(['enum_id' => $id, 'name' => $name]);
    }
    foreach (\App\Services\WorkspaceAccess::CODES as $id => $code) {
        DB::table('enum_list_permissions')->insert(['enum_id' => $id + 1, 'scope' => str_starts_with($code, 'system.') ? 1 : 2, 'name' => $code]);
    }
    DB::table('enum_audit_reasons')->insert(['enum_id' => 80, 'name' => 'imported.reason']);
    DB::table('enum_audit_reference_types')->insert(['enum_id' => 90, 'name' => 'imported.type']);
    $scopeSeeds = DB::table('enum_scopes')->orderBy('enum_id')->get()->toJson();
    $fields = function (Blueprint $table): void {
        $table->integer('created_by_id');
        $table->dateTime('created_on');
        $table->integer('modified_by_id');
        $table->dateTime('modified_on');
        $table->foreign('created_by_id')->references('user_id')->on('users');
        $table->foreign('modified_by_id')->references('user_id')->on('users');
    };
    foreach (['statuses' => 'status_id', 'roles' => 'role_id', 'teams' => 'team_id'] as $name => $id) {
        Schema::create($name, function (Blueprint $table) use ($name, $id, $fields): void {
            $table->integer($id)->primary();
            $table->string('name');
            $table->string('description')->nullable();
            if ($name !== 'teams') {
                $table->integer('project_id')->nullable();
                $table->integer('scope')->default(0);
                $table->foreign('project_id')->references('project_id')->on('projects');
                $table->foreign('scope')->references('enum_id')->on('enum_scopes');
            } else {
                $table->integer('manager_id');
                $table->foreign('manager_id')->references('user_id')->on('users');
            }
            $fields($table);
        });
    }
    Schema::create('role_permissions', function (Blueprint $table) use ($fields): void {
        $table->integer('permission_num');
        $table->integer('role_id');
        $table->integer('name');
        $table->integer('flag');
        $table->primary(['permission_num', 'role_id']);
        $table->foreign('role_id')->references('role_id')->on('roles');
        $table->foreign('name')->references('enum_id')->on('enum_list_permissions');
        $table->foreign('flag')->references('enum_id')->on('enum_permission_flags');
        $fields($table);
    });
    foreach (['link_users_roles' => ['user_id', 'role_id'], 'link_teams_users' => ['team_id', 'user_id'], 'link_teams_roles' => ['team_id', 'role_id']] as $name => $columns) {
        Schema::create($name, function (Blueprint $table) use ($columns, $fields): void {
            foreach ($columns as $column) {
                $table->integer($column);
                $target = ['user_id' => 'users', 'role_id' => 'roles', 'team_id' => 'teams'][$column];
                $table->foreign($column)->references($column)->on($target);
            }
            $table->primary($columns);
            $fields($table);
        });
    }
    Schema::create('link_tasks_statuses', function (Blueprint $table) use ($fields): void {
        $table->integer('task_id');
        $table->integer('status_id');
        $table->primary(['task_id', 'status_id']);
        $table->foreign('status_id')->references('status_id')->on('statuses');
        $fields($table);
    });
    Schema::create('link_tasks_users_roles_teams', function (Blueprint $table) use ($fields): void {
        $table->integer('task_link_num');
        $table->integer('task_id');
        $table->integer('project_id');
        $table->integer('user_id')->nullable();
        $table->integer('role_id')->nullable();
        $table->integer('team_id')->nullable();
        $table->primary(['task_link_num', 'task_id', 'project_id']);
        $table->foreign(['task_id', 'project_id'])->references(['task_id', 'project_id'])->on('tasks');
        $table->foreign('project_id')->references('project_id')->on('projects');
        $table->foreign('user_id')->references('user_id')->on('users');
        $table->foreign('role_id')->references('role_id')->on('roles');
        $table->foreign('team_id')->references('team_id')->on('teams');
        $fields($table);
    });
    Schema::create('audit_log', function (Blueprint $table): void {
        $table->dateTime('time_logged');
        $table->integer('user_id');
        $table->integer('audit_reason')->default(0);
        $table->primary(['time_logged', 'user_id']);
        $table->foreign('user_id')->references('user_id')->on('users');
        $table->foreign('audit_reason')->references('enum_id')->on('enum_audit_reasons');
    });
    Schema::create('link_audit_log_all', function (Blueprint $table): void {
        $table->integer('audit_link_num');
        $table->dateTime('time_logged');
        $table->integer('creator_user_id');
        $table->integer('reference_type')->default(0);
        foreach (['user_id', 'project_id', 'task_id', 'comment_id', 'status_id', 'team_id', 'role_id', 'permission_num'] as $column) {
            $table->integer($column)->nullable();
        }
        $table->primary(['audit_link_num', 'time_logged', 'creator_user_id']);
        $table->foreign(['time_logged', 'creator_user_id'])->references(['time_logged', 'user_id'])->on('audit_log');
        $table->foreign('reference_type')->references('enum_id')->on('enum_audit_reference_types');
        $table->foreign('user_id')->references('user_id')->on('users');
        $table->foreign('project_id')->references('project_id')->on('projects');
        $table->foreign(['task_id', 'project_id'])->references(['task_id', 'project_id'])->on('tasks');
        $table->foreign('status_id')->references('status_id')->on('statuses');
        $table->foreign('team_id')->references('team_id')->on('teams');
        $table->foreign('role_id')->references('role_id')->on('roles');
    });
    $tables = Schema::getTableListing();
    DB::table('users')->insert([
        'user_id' => 20, 'is_superuser' => 0, 'email' => 'member@example.test',
        'first_name' => 'Existing', 'last_name' => 'Member', 'password' => password_hash('member-password-123', PASSWORD_BCRYPT), ...stamp(20),
    ]);
    $migration->up();
    check(DB::table('users')->count() === 1 && Schema::getTableListing() === $tables, 'Migration must preserve native tables and data.');
    DB::table('audit_log')->insert(['time_logged' => '2026-01-01 00:00:00', 'user_id' => 20, 'audit_reason' => 80]);

    $client = [];
    [$status, $body] = api('GET', '/api/workspace', [], $client);
    check($status === 200 && $body['installed'] === false && $body['workspace'] === 'Test Workspace', 'Workspace must use APP_NAME before setup.');
    $token = $body['csrfToken'];
    check(is_string($token) && $token !== '' && $body['users'] === [], 'Anonymous workspace must include CSRF but no users.');
    [$status] = api('POST', '/api/projects', [], $client, $token);
    check($status === 401, 'Anonymous mutations must require authentication.');

    $setup = ['name' => 'Test Admin', 'email' => 'admin@example.test', 'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123'];
    [$status] = api('POST', '/api/setup', $setup, $client);
    check($status === 419, 'Real CSRF middleware must reject missing tokens.');
    DB::table('users')->insert([
        'user_id' => 90, 'is_superuser' => 1, 'email' => 'placeholder@example.test',
        'first_name' => 'Placeholder', 'last_name' => 'Admin', 'password' => 'passwordDefault', ...stamp(90),
    ]);
    [$status, $body] = api('GET', '/api/workspace', [], $client);
    check($body['installed'] === true && $body['user'] === null && $body['projects'] === [], 'Placeholder superuser must make workspace login-only.');
    [$status] = api('POST', '/api/setup', $setup, $client, $token);
    check($status === 409, 'Placeholder superuser must block setup takeover.');
    [$status] = api('POST', '/api/login', ['email' => 'placeholder@example.test', 'password' => 'passwordDefault'], $client, $token);
    check($status === 422, 'Plaintext placeholders must never authenticate.');
    DB::table('users')->where('user_id', 90)->delete();
    [$status] = api('POST', '/api/setup', [...$setup, 'password' => 'short', 'password_confirmation' => 'short'], $client, $token);
    check($status === 422, 'Setup must enforce a 12-character confirmed password.');
    [$status] = api('POST', '/api/setup', [...$setup, 'password_confirmation' => 'not-the-same'], $client, $token, '127.0.0.2');
    check($status === 422, 'Setup must require matching password confirmation.');
    [$status, $body] = api('POST', '/api/setup', $setup, $client, $token, '127.0.0.2');
    check($status === 200 && $body['ok'] && $body['csrfToken'] !== $token, 'Setup must succeed and rotate CSRF.');
    $token = $body['csrfToken'];
    $admin = DB::table('users')->where('email', $setup['email'])->first();
    check($admin->user_id === 21 && $admin->created_by_id === 21 && $admin->modified_by_id === 21, 'Setup ID must start above imported users and self-reference.');
    check($admin->password !== $setup['password'] && password_verify($setup['password'], $admin->password), 'Setup must persist only a password hash.');
    check(DB::table('statuses')->count() === 0, 'Setup must not seed invented statuses.');
    [$status] = api('POST', '/api/setup', $setup, $client, $token, '127.0.0.3');
    check($status === 409 && DB::table('users')->where('is_superuser', 1)->count() === 1, 'Setup must not create another superuser.');

    foreach ([70, 80] as $projectId) {
        DB::table('projects')->insert(['project_id' => $projectId, 'name' => 'Imported '.$projectId, 'description' => null, 'deadline' => '2026-12-20', ...stamp(21)]);
        DB::table('tasks')->insert(['project_id' => $projectId, 'task_id' => 7, 'name' => 'Original '.$projectId, 'description' => null, 'deadline' => '2026-12-19', ...stamp(21)]);
    }
    foreach ([['status_id' => 10, 'project_id' => null, 'scope' => 3, 'name' => 'Queued'], ['status_id' => 11, 'project_id' => 70, 'scope' => 2, 'name' => 'Review'], ['status_id' => 12, 'project_id' => null, 'scope' => 1, 'name' => 'Completed']] as $statusRow) {
        DB::table('statuses')->insert([...$statusRow, ...stamp(21)]);
    }
    DB::table('link_tasks_statuses')->insert(['task_id' => 7, 'status_id' => 11, ...stamp(21)]);
    [$status, $body] = api('GET', '/api/workspace', [], $client);
    check($status === 200 && $body['workspace'] === 'Test Workspace' && count($body['users']) === 2, 'Workspace name must remain APP_NAME after setup.');
    check(! str_contains(json_encode($body), 'password'), 'Workspace must not expose password fields or hashes.');
    $tasks = array_column($body['tasks'], null, 'id');
    check(isset($tasks['70:7'], $tasks['80:7']), 'Composite task IDs must be stable and distinct.');
    check($tasks['70:7']['statusId'] === null && $tasks['70:7']['statusAmbiguous'] && $tasks['80:7']['statusAmbiguous'] && ! array_key_exists('priority', $tasks['70:7']), 'Duplicate task IDs must report ambiguous statuses without invented priority.');
    check(count($body['statuses']) === 3 && $body['statuses'][0]['name'] === 'Queued' && $body['statuses'][1]['projectId'] === '70', 'Status options must come from native records and preserve project scope.');
    check(in_array('imported.reason', array_column($body['activity'], 'action'), true), 'Unlinked historical audit events must be included.');

    $project = ['name' => 'New Project', 'description' => 'Native persistence', 'deadline' => '2026-12-22'];
    [$status, $body] = api('POST', '/api/projects', $project, $client, $token);
    check($status === 201 && $body['id'] === '81' && DB::table('projects')->where('project_id', 81)->exists(), 'Project IDs must allocate above imported maxima.');
    [$status] = api('POST', '/api/projects', [...$project, 'description' => str_repeat('a', 256)], $client, $token);
    check($status === 422, 'Description must fit native varchar(255).');
    [$status] = api('POST', '/api/projects', [...$project, 'deadline' => null], $client, $token);
    check($status === 422, 'Native deadline must be required.');
    [$status] = api('POST', '/api/projects', [...$project, 'deadline' => '12/22/2026'], $client, $token);
    check($status === 422, 'Deadline must use Y-m-d.');

    $task = ['name' => 'New Task', 'description' => 'Task persistence', 'deadline' => '2026-12-21', 'assigneeIds' => ['20', '21'], 'statusId' => '10'];
    [$status, $body] = api('POST', '/api/projects/81/tasks', $task, $client, $token);
    check($status === 201 && $body['id'] === '81:8' && DB::table('tasks')->where('task_id', 8)->where('project_id', 81)->exists(), 'Task IDs must allocate above imported maxima and persist natively.');
    foreach (['Existing Member', '9999'] as $badAssignee) {
        [$status] = api('POST', '/api/projects/81/tasks', [...$task, 'assigneeIds' => [$badAssignee]], $client, $token);
        check($status === 422, 'Assignee must be an existing numeric user ID.');
    }
    [$status] = api('POST', '/api/projects/81/tasks', [...$task, 'statusId' => '9999'], $client, $token);
    check($status === 422, 'Status ID must exist.');
    [$status] = api('POST', '/api/projects/81/tasks', [...$task, 'statusId' => '11'], $client, $token);
    check($status === 422 && DB::table('tasks')->count() === 3, 'Foreign-project status must fail and roll back task insertion.');
    [$status] = api('POST', '/api/projects/81/tasks', [...$task, 'priority' => 'Urgent'], $client, $token);
    check($status === 422, 'Unsupported priority must not persist.');
    [$status] = api('PATCH', '/api/projects/70/tasks/7/status', ['statusId' => '12'], $client, $token);
    check($status === 409 && DB::table('link_tasks_statuses')->where('task_id', 7)->value('status_id') === 11, 'Status mutation must reject duplicate task IDs without touching links.');
    [$status] = api('PUT', '/api/projects/80/tasks/7', [...$task, 'name' => 'Edited Task', 'assigneeIds' => [], 'statusId' => null], $client, $token);
    check($status === 200 && DB::table('tasks')->where('project_id', 80)->where('task_id', 7)->value('name') === 'Edited Task', 'PUT must persist native task fields.');
    check(DB::table('tasks')->where('project_id', 70)->where('task_id', 7)->value('name') === 'Original 70', 'PUT must not mutate the same task ID in another project.');
    [$status] = api('PATCH', '/api/projects/81/tasks/7/status', ['statusId' => '12'], $client, $token);
    check($status === 404, 'Cross-project task lookup must fail.');
    [$status, $body] = api('GET', '/api/workspace', [], $client);
    $tasks = array_column($body['tasks'], null, 'id');
    check($tasks['70:7']['statusId'] === null && $tasks['80:7']['statusId'] === null && $tasks['81:8']['status'] === 'Queued', 'Ambiguous status links must not be attributed to either project.');
    check($tasks['81:8']['assigneeIds'] === ['20', '21'] && $tasks['81:8']['assignee'] === 'Existing Member, Test Admin' && $tasks['80:7']['assigneeIds'] === [], 'Multiple direct assignees must round-trip as IDs and display names.');
    check(count($body['activity']) >= 5 && isset($body['activity'][0]['at'], $body['activity'][0]['user']), 'Activity must be durable and serialized.');

    DB::table('roles')->insert(['role_id' => 4, 'name' => 'Reviewer', 'project_id' => 81, 'scope' => 2, ...stamp(21)]);
    DB::table('teams')->insert(['team_id' => 5, 'name' => 'Review Team', 'manager_id' => 21, ...stamp(21)]);
    DB::table('link_tasks_users_roles_teams')->insert(['task_link_num' => 40, 'task_id' => 8, 'project_id' => 81, 'user_id' => 20, 'role_id' => 4, 'team_id' => 5, ...stamp(21)]);
    foreach ([['task_link_num' => 41, 'role_id' => 4, 'team_id' => null], ['task_link_num' => 42, 'role_id' => null, 'team_id' => 5], ['task_link_num' => 43, 'role_id' => null, 'team_id' => null]] as $link) {
        DB::table('link_tasks_users_roles_teams')->insert([...$link, 'task_id' => 8, 'project_id' => 81, 'user_id' => null, ...stamp(21)]);
    }
    $preservedLinks = DB::table('link_tasks_users_roles_teams')->where('task_link_num', '>=', 40)->orderBy('task_link_num')->get()->toJson();
    [$status] = api('PUT', '/api/projects/81/tasks/8', [...$task, 'assigneeIds' => [], 'statusId' => null], $client, $token);
    check($status === 200 && DB::table('link_tasks_users_roles_teams')->where('task_id', 8)->count() === 4 && DB::table('link_tasks_users_roles_teams')->where('task_link_num', '>=', 40)->orderBy('task_link_num')->get()->toJson() === $preservedLinks, 'Clearing direct users must preserve mixed, role-only, team-only and empty links verbatim.');
    [$status, $body] = api('GET', '/api/workspace', [], $client);
    $tasks = array_column($body['tasks'], null, 'id');
    check($tasks['81:8']['statusId'] === null && $tasks['81:8']['status'] === '' && ! $tasks['81:8']['statusAmbiguous'] && $tasks['81:8']['assigneeIds'] === [] && $tasks['81:8']['linkedAssignments'][0]['role'] === 'Reviewer', 'Unassigned status and preserved mixed assignments must serialize truthfully.');
    [$status] = api('PATCH', '/api/projects/81/tasks/8/status', ['statusId' => '12'], $client, $token);
    check($status === 200, 'Unique task status must be writable by ID.');
    DB::table('link_tasks_statuses')->insert(['task_id' => 8, 'status_id' => 10, ...stamp(21)]);
    [$status] = api('PATCH', '/api/projects/81/tasks/8/status', ['statusId' => null], $client, $token);
    check($status === 409 && DB::table('link_tasks_statuses')->where('task_id', 8)->count() === 2, 'Multiple status links must not be silently collapsed.');
    [$status] = api('PUT', '/api/projects/81/tasks/8', [...$task, 'statusId' => null], $client, $token);
    check($status === 200 && DB::table('link_tasks_statuses')->where('task_id', 8)->count() === 2, 'Content edits with null status must preserve multiple status links.');
    $unchangedLinks = DB::table('link_tasks_users_roles_teams')->where('task_id', 8)->orderBy('task_link_num')->get()->toJson();
    [$status] = api('PUT', '/api/projects/81/tasks/8', [...$task, 'statusId' => null], $client, $token);
    check($status === 200 && DB::table('link_tasks_users_roles_teams')->where('task_id', 8)->orderBy('task_link_num')->get()->toJson() === $unchangedLinks, 'Unchanged direct assignments must retain link numbers and creation/modification metadata.');
    [$status, $body] = api('GET', '/api/workspace', [], $client);
    $latest = $body['activity'][0];
    check($status === 200 && $latest['action'] === 'task.updated' && $latest['references'][0]['type'] === 'tasks' && $latest['references'][0]['project_id'] === '81' && $latest['references'][0]['task_id'] === '8' && str_contains($latest['details'], 'New Task'), 'Native audit references must identify the actual composite task and derive its current display name.');
    check(DB::table('enum_scopes')->orderBy('enum_id')->get()->toJson() === $scopeSeeds && DB::table('enum_audit_reasons')->where('enum_id', 80)->value('name') === 'imported.reason' && DB::table('enum_audit_reference_types')->where('enum_id', 90)->value('name') === 'imported.type', 'Known enum IDs and seed values must never be overwritten.');

    $projectCount = DB::table('projects')->count();
    $activityCount = DB::table('audit_log')->count();
    $referenceCount = DB::table('link_audit_log_all')->count();
    DB::unprepared("CREATE TRIGGER reject_test_activity BEFORE INSERT ON link_audit_log_all BEGIN SELECT RAISE(FAIL, 'test audit failure'); END");
    [$status] = api('POST', '/api/projects', $project, $client, $token);
    check($status === 500, 'Injected audit failure must abort mutation.');
    check(DB::table('projects')->count() === $projectCount && DB::table('audit_log')->count() === $activityCount && DB::table('link_audit_log_all')->count() === $referenceCount, 'Core write, audit and native reference must roll back together.');
    DB::unprepared('DROP TRIGGER reject_test_activity');
    [$status] = api('POST', '/api/projects', $project, $client, $token);
    check($status === 201, 'Mutation must succeed after audit failure rolls back.');
    $projectCount++;
    $advanceTime = false;
    [$status, $body] = api('POST', '/api/projects', $project, $client, $token);
    check($status === 409 && str_contains($body['message'], 'this second') && DB::table('projects')->count() === $projectCount, 'Same-actor same-second audit collision must return 409 and roll back the mutation.');
    check(DB::table('audit_log')->max('time_logged') === now()->format('Y-m-d H:i:s'), 'Audit timestamps must not be fabricated in the future.');
    $advanceTime = true;

    $memberClient = [];
    [, $memberWorkspace] = api('GET', '/api/workspace', [], $memberClient);
    [$status, $memberLogin] = api('POST', '/api/login', ['email' => 'member@example.test', 'password' => 'member-password-123'], $memberClient, $memberWorkspace['csrfToken'], '127.0.0.22');
    check($status === 200, 'A non-superuser must be able to log in.');
    $memberToken = $memberLogin['csrfToken'];
    [$status, $memberWorkspace] = api('GET', '/api/workspace', [], $memberClient);
    check($status === 200 && $memberWorkspace['projects'] === [] && $memberWorkspace['tasks'] === [] && $memberWorkspace['users'] === [] && $memberWorkspace['activity'] === [], 'Users without permissions must receive no private lists.');
    [$status] = api('POST', '/api/projects', $project, $memberClient, $memberToken);
    check($status === 403, 'An unprivileged user cannot create projects.');

    [$status, $createdRole] = api('POST', '/api/roles', ['name' => 'Project editor', 'scope' => 'project', 'projectId' => '81', 'permissions' => ['project.projects' => 'read', 'project.tasks' => 'write']], $client, $token);
    check($status === 201, 'Superusers can create project-scoped roles.');
    [$status, $createdTeam] = api('POST', '/api/teams', ['name' => 'Editors', 'description' => 'Project editors', 'managerId' => '21', 'memberIds' => ['20'], 'roleIds' => [$createdRole['id']]], $client, $token);
    check($status === 201, 'Superusers can create teams with native membership and roles.');
    [$status] = api('PUT', '/api/projects/81/tasks/8', [...$task, 'assigneeIds' => [], 'statusId' => null, 'teamIds' => [$createdTeam['id']]], $client, $token);
    check($status === 200 && DB::table('link_tasks_users_roles_teams')->where('task_link_num', 40)->exists() && DB::table('link_tasks_users_roles_teams')->where('task_id', 8)->whereNull('user_id')->whereNull('role_id')->where('team_id', $createdTeam['id'])->exists(), 'Task team updates must preserve mixed assignments.');
    [$status, $memberWorkspace] = api('GET', '/api/workspace', [], $memberClient);
    check($status === 200 && array_column($memberWorkspace['projects'], 'id') === ['81'] && $memberWorkspace['capabilities']['projects']['81']['project.tasks'] === 'write', 'Team roles must grant access only to their project.');
    check($memberWorkspace['users'] === [] && $memberWorkspace['activity'] === [] && ! str_contains(json_encode($memberWorkspace), 'Imported 70'), 'Restricted workspace must not leak user, audit, or other-project data.');
    $hiddenLinks = DB::table('link_tasks_users_roles_teams')->where('project_id', 81)->where('task_id', 8)->orderBy('task_link_num')->get()->toJson();
    [$status] = api('PUT', '/api/projects/81/tasks/8', [...$task, 'assigneeIds' => [], 'teamIds' => [], 'statusId' => null], $memberClient, $memberToken);
    check($status === 200 && DB::table('link_tasks_users_roles_teams')->where('project_id', 81)->where('task_id', 8)->orderBy('task_link_num')->get()->toJson() === $hiddenLinks, 'Hidden empty assignment arrays must preserve all existing task links.');
    [$status] = api('PUT', '/api/projects/81/tasks/8', [...$task, 'assigneeIds' => ['20'], 'statusId' => null], $memberClient, $memberToken);
    check($status === 403, 'A task editor without user visibility cannot supply nonempty user assignments.');
    [$status] = api('PUT', '/api/projects/81/tasks/8', [...$task, 'assigneeIds' => [], 'teamIds' => [$createdTeam['id']], 'statusId' => null], $memberClient, $memberToken);
    check($status === 403, 'A task editor without full team visibility cannot supply team assignments.');
    [$status] = api('POST', '/api/projects/81/tasks', [...$task, 'assigneeIds' => [], 'teamIds' => [], 'statusId' => null], $memberClient, $memberToken);
    check($status === 201, 'A task editor without user visibility can create an unassigned task.');
    [$status] = api('POST', '/api/projects/81/tasks', [...$task, 'assigneeIds' => ['20'], 'statusId' => null], $memberClient, $memberToken);
    check($status === 403, 'A task editor without user visibility cannot create assigned tasks.');
    [$status, $roleReader] = api('POST', '/api/roles', ['name' => 'Role and team reader', 'scope' => 'global', 'projectId' => null, 'permissions' => ['system.roles' => 'read', 'system.teams' => 'write']], $client, $token);
    check($status === 201, 'The fixture role reader must be created.');
    [$status] = api('PUT', '/api/users/20/roles', ['roleIds' => [$roleReader['id']]], $client, $token);
    check($status === 200, 'The fixture role reader must be assigned.');
    [$status, $listedRoles] = api('GET', '/api/roles', [], $memberClient);
    check($status === 200 && ! in_array($createdRole['id'], array_column($listedRoles['roles'], 'id'), true), 'Project roles require project.roles read even when the project and system roles are visible.');
    [$status, $memberWorkspace] = api('GET', '/api/workspace', [], $memberClient);
    $memberTask = array_column($memberWorkspace['tasks'], null, 'id')['81:8'];
    check(! in_array($createdRole['id'], array_column($memberWorkspace['roles'], 'id'), true) && $memberWorkspace['teams'] === [] && $memberTask['teamIds'] === [] && $memberTask['linkedAssignments'] === [] && $memberTask['assignee'] === '', 'Workspace role and team data must honor all relevant visibility permissions.');
    [$status] = api('POST', '/api/teams', ['name' => 'Hidden team', 'managerId' => '20', 'memberIds' => [], 'roleIds' => []], $memberClient, $memberToken);
    check($status === 403, 'Team management requires user and role visibility in addition to team write access.');
    [$status] = api('PATCH', '/api/projects/81/tasks/8/status', ['statusId' => null], $memberClient, $memberToken);
    check($status === 409, 'Authorized project task writes still enforce native status ambiguity.');
    [$status] = api('PATCH', '/api/projects/70/tasks/7/status', ['statusId' => null], $memberClient, $memberToken);
    check($status === 403, 'Project role must not grant writes to another project.');
    [$status] = api('POST', '/api/teams', ['name' => 'Escalate', 'managerId' => '20', 'memberIds' => ['20'], 'roleIds' => [$createdRole['id']]], $memberClient, $memberToken);
    check($status === 403, 'A non-superuser cannot change privilege-bearing team membership.');
    [$status] = api('PUT', '/api/roles/'.$createdRole['id'], ['name' => 'Project viewer', 'permissions' => ['project.projects' => 'read', 'project.tasks' => 'read']], $memberClient, $memberToken);
    check($status === 403, 'A non-superuser cannot edit role permissions.');
    [$status] = api('PUT', '/api/roles/'.$createdRole['id'], ['name' => 'Project viewer', 'permissions' => ['project.projects' => 'read', 'project.tasks' => 'read']], $client, $token);
    check($status === 200, 'A superuser can update a role.');
    [$status] = api('PATCH', '/api/projects/81/tasks/8/status', ['statusId' => null], $memberClient, $memberToken);
    check($status === 403, 'Reducing a role permission must take effect on the next request.');
    [$status] = api('PUT', '/api/roles/'.$createdRole['id'], ['name' => 'Project editor', 'permissions' => ['project.projects' => 'read', 'project.tasks' => 'write']], $client, $token);
    check($status === 200, 'A superuser can restore a role permission.');

    [$status] = api('POST', '/api/roles', ['name' => 'Invalid', 'scope' => 'project', 'projectId' => '81', 'permissions' => ['system.users' => 'write']], $client, $token);
    check($status === 422, 'Project roles cannot contain system permissions.');
    [$status, $globalProjectRole] = api('POST', '/api/roles', ['name' => 'All-project viewer', 'scope' => 'all-projects', 'projectId' => null, 'permissions' => ['project.projects' => 'read', 'project.tasks' => 'none']], $client, $token);
    check($status === 201, 'All-project roles use the native global scope.');
    [$status] = api('PUT', '/api/users/20/roles', ['roleIds' => [$globalProjectRole['id']]], $client, $token);
    check($status === 200, 'A global role can be assigned directly.');
    [$status, $memberWorkspace] = api('GET', '/api/workspace', [], $memberClient);
    check($status === 200 && count($memberWorkspace['projects']) === $projectCount && $memberWorkspace['capabilities']['projects']['70']['project.tasks'] === 'none' && $memberWorkspace['capabilities']['projects']['81']['project.tasks'] === 'write', 'Direct and team roles combine while project-specific writes remain scoped.');
    [$status] = api('PATCH', '/api/projects/70/tasks/7/status', ['statusId' => null], $memberClient, $memberToken);
    check($status === 403, 'All-project read does not confer task writes.');

    [$status, $globalRole] = api('POST', '/api/roles', ['name' => 'User creator', 'scope' => 'system', 'projectId' => null, 'permissions' => ['system.users' => 'write']], $client, $token);
    check($status === 201, 'System roles must be persisted as global native roles.');
    [$status] = api('PUT', '/api/users/20/roles', ['roleIds' => [$globalRole['id']]], $client, $token);
    check($status === 200, 'A superuser can update direct user roles.');
    $newUser = ['firstName' => 'New', 'lastName' => 'Person', 'email' => 'new@example.test', 'password' => 'strong-password-123', 'roleIds' => []];
    [$status, $createdUser] = api('POST', '/api/users', $newUser, $memberClient, $memberToken);
    check($status === 201 && (int) DB::table('users')->where('user_id', $createdUser['id'])->value('is_superuser') === 0 && password_verify($newUser['password'], DB::table('users')->where('user_id', $createdUser['id'])->value('password')), 'User creators may create only hashed, non-superuser accounts.');
    [$status] = api('POST', '/api/users', [...$newUser, 'email' => 'escalate@example.test', 'roleIds' => [$globalRole['id']]], $memberClient, $memberToken);
    check($status === 403 && ! DB::table('users')->where('email', 'escalate@example.test')->exists(), 'User creation must not delegate roles for non-superusers.');
    [$status] = api('POST', '/api/users', [...$newUser, 'email' => 'probe@example.test', 'roleIds' => ['2147483647']], $memberClient, $memberToken);
    check($status === 403, 'A user manager without role authority cannot probe role existence.');
    [$status] = api('POST', '/api/users', [...$newUser, 'email' => 'admin2@example.test', 'isSuperuser' => true], $memberClient, $memberToken);
    check($status === 422, 'User creation must reject superuser fields.');
    DB::table('enum_permission_flags')->insert(['enum_id' => 99, 'name' => 'write']);
    [$status] = api('POST', '/api/users', [...$newUser, 'email' => 'ambiguous@example.test'], $memberClient, $memberToken);
    check($status === 403, 'Ambiguous flags must fail closed.');
    DB::table('enum_permission_flags')->where('enum_id', 99)->delete();
    [$status] = api('PUT', '/api/teams/'.$createdTeam['id'], ['name' => 'Editors', 'description' => 'Project editors', 'managerId' => '21', 'memberIds' => [], 'roleIds' => [$createdRole['id']]], $client, $token);
    check($status === 200, 'A superuser can revoke team membership.');
    [$status, $memberWorkspace] = api('GET', '/api/workspace', [], $memberClient);
    check($status === 200 && $memberWorkspace['projects'] === [] && $memberWorkspace['tasks'] === [], 'Membership revocation must apply on the next request.');
    [$status] = api('PATCH', '/api/projects/81/tasks/8/status', ['statusId' => null], $memberClient, $memberToken);
    check($status === 403, 'Revoked project permissions must block writes immediately.');

    [$status, $managerGlobal] = api('POST', '/api/roles', ['name' => 'Global manager', 'scope' => 'global', 'projectId' => null, 'permissions' => ['system.users' => 'write', 'system.roles' => 'write', 'system.teams' => 'write', 'project.projects' => 'read', 'project.tasks' => 'read']], $client, $token);
    check($status === 201, 'A global role may contain system and all-project permissions together.');
    [$status, $managerProject] = api('POST', '/api/roles', ['name' => 'Project manager', 'scope' => 'project', 'projectId' => '81', 'permissions' => ['project.roles' => 'write', 'project.tasks' => 'write', 'project.teams' => 'write']], $client, $token);
    check($status === 201, 'The fixture project manager role must be created.');
    [$status] = api('PUT', '/api/users/20/roles', ['roleIds' => [$managerGlobal['id'], $managerProject['id']]], $client, $token);
    check($status === 200, 'The fixture manager roles must be assigned.');
    [$status, $visibleRoles] = api('GET', '/api/roles', [], $memberClient);
    check($status === 200 && in_array($createdRole['id'], array_column($visibleRoles['roles'], 'id'), true), 'Project roles become visible when project.roles read is granted.');
    [$status, $delegatedProject] = api('POST', '/api/roles', ['name' => 'Delegated editor', 'scope' => 'project', 'projectId' => '81', 'permissions' => ['project.tasks' => 'write', 'project.roles' => 'write']], $memberClient, $memberToken);
    check($status === 201, 'A project role manager may grant capabilities they hold in that project.');
    [$status] = api('PUT', '/api/roles/'.$delegatedProject['id'], ['name' => 'Delegated viewer', 'permissions' => ['project.tasks' => 'read']], $memberClient, $memberToken);
    check($status === 200, 'A project role manager may update a role whose existing and requested permissions are delegable.');
    [$status, $delegatedUser] = api('POST', '/api/users', [...$newUser, 'email' => 'delegated@example.test', 'roleIds' => [$delegatedProject['id']]], $memberClient, $memberToken);
    check($status === 201 && DB::table('link_users_roles')->where('user_id', $delegatedUser['id'])->where('role_id', $delegatedProject['id'])->exists(), 'User creation may assign a role that the actor can delegate.');
    [$status] = api('POST', '/api/roles', ['name' => 'Wrong project', 'scope' => 'project', 'projectId' => '70', 'permissions' => ['project.tasks' => 'read']], $memberClient, $memberToken);
    check($status === 403, 'Project role write access must not extend to other projects.');
    [$status] = api('POST', '/api/roles', ['name' => 'All-project escalation', 'scope' => 'global', 'projectId' => null, 'permissions' => ['project.tasks' => 'write']], $memberClient, $memberToken);
    check($status === 403, 'A project-specific write must never authorize all-project delegation, including future projects.');
    [$status] = api('POST', '/api/roles', ['name' => 'System escalation', 'scope' => 'global', 'projectId' => null, 'permissions' => ['system.audit' => 'read']], $memberClient, $memberToken);
    check($status === 403, 'Role authoring cannot grant system permissions the actor lacks.');
    [$status] = api('POST', '/api/roles', ['name' => 'Latent system permission', 'scope' => 'project', 'projectId' => '81', 'permissions' => ['system.users' => 'none']], $memberClient, $memberToken);
    check($status === 422, 'Project role authoring must reject even inactive system permissions.');
    [$status, $mixedGlobal] = api('POST', '/api/roles', ['name' => 'Delegated mixed global', 'scope' => 'global', 'projectId' => null, 'permissions' => ['system.users' => 'read', 'project.tasks' => 'read']], $memberClient, $memberToken);
    check($status === 201, 'A global role may delegate both system and all-project permissions held globally.');
    [$status] = api('PUT', '/api/users/'.$createdUser['id'].'/roles', ['roleIds' => [$delegatedProject['id'], $mixedGlobal['id']]], $memberClient, $memberToken);
    check($status === 200, 'User role management may assign roles delegable at their respective scopes.');
    [$status] = api('PUT', '/api/users/21/roles', ['roleIds' => []], $memberClient, $memberToken);
    check($status === 403, 'A non-superuser cannot modify a superuser account.');
    [$status, $highRole] = api('POST', '/api/roles', ['name' => 'Audit administrator', 'scope' => 'global', 'projectId' => null, 'permissions' => ['system.audit' => 'write']], $client, $token);
    check($status === 201, 'The fixture privileged role must be created.');
    [$status] = api('PUT', '/api/users/'.$createdUser['id'].'/roles', ['roleIds' => [$highRole['id']]], $memberClient, $memberToken);
    check($status === 403, 'User role management cannot assign a role above the actor.');
    [$status] = api('PUT', '/api/roles/'.$highRole['id'], ['name' => 'Downgraded', 'permissions' => []], $memberClient, $memberToken);
    check($status === 403, 'A role manager cannot modify an existing role above their own permissions.');
    [$status, $latentRole] = api('POST', '/api/roles', ['name' => 'Imported malformed role', 'scope' => 'project', 'projectId' => '81', 'permissions' => []], $client, $token);
    check($status === 201, 'The fixture imported role must be created.');
    DB::table('role_permissions')->insert(['permission_num' => DB::table('role_permissions')->max('permission_num') + 1, 'role_id' => (int) $latentRole['id'], 'name' => DB::table('enum_list_permissions')->where('name', 'system.users')->value('enum_id'), 'flag' => DB::table('enum_permission_flags')->where('name', 'none')->value('enum_id'), ...stamp(21)]);
    [$status] = api('PUT', '/api/users/'.$createdUser['id'].'/roles', ['roleIds' => [$latentRole['id']]], $memberClient, $memberToken);
    check($status === 403, 'Imported project roles with latent system permissions cannot be delegated.');
    [$status] = api('PUT', '/api/roles/'.$latentRole['id'], ['name' => 'Malformed', 'permissions' => []], $memberClient, $memberToken);
    check($status === 409, 'Imported roles with invalid permissions cannot be edited by non-superusers.');
    [$status] = api('PUT', '/api/users/'.$createdUser['id'].'/roles', ['roleIds' => [$highRole['id']]], $client, $token);
    check($status === 200, 'The fixture privileged role must be assigned by a superuser.');
    [$status] = api('PUT', '/api/users/'.$createdUser['id'].'/roles', ['roleIds' => []], $memberClient, $memberToken);
    check($status === 403, 'Replacing user roles must also authorize removal of existing roles.');
    [$status, $roleFreeTeam] = api('POST', '/api/teams', ['name' => 'Role-free team', 'managerId' => '20', 'memberIds' => ['20'], 'roleIds' => []], $memberClient, $memberToken);
    check($status === 201, 'Team managers may create teams without roles.');
    [$status] = api('PUT', '/api/teams/'.$roleFreeTeam['id'], ['name' => 'Updated team', 'managerId' => '20', 'memberIds' => [$createdUser['id']], 'roleIds' => []], $memberClient, $memberToken);
    check($status === 200, 'Team managers may update membership of role-free teams.');
    [$status] = api('PUT', '/api/teams/'.$roleFreeTeam['id'], ['name' => 'Escalate', 'managerId' => '20', 'memberIds' => ['20'], 'roleIds' => [$delegatedProject['id']]], $memberClient, $memberToken);
    check($status === 403, 'Non-superusers cannot add roles to teams.');
    [$status] = api('PUT', '/api/teams/'.$createdTeam['id'], ['name' => 'Escalate', 'managerId' => '20', 'memberIds' => ['20'], 'roleIds' => []], $memberClient, $memberToken);
    check($status === 403, 'Non-superusers cannot change membership of a role-bearing team, even when removing its roles.');

    $access = $application->make(\App\Services\WorkspaceAccess::class);
    $permissionId = DB::table('enum_list_permissions')->where('name', 'system.audit')->value('enum_id');
    $writeFlag = DB::table('enum_permission_flags')->where('name', 'write')->value('enum_id');
    $noneFlag = DB::table('enum_permission_flags')->where('name', 'none')->value('enum_id');
    $duplicateRole = (int) $highRole['id'];
    DB::table('link_users_roles')->insert(['user_id' => 20, 'role_id' => $duplicateRole, ...stamp(21)]);
    DB::table('role_permissions')->insert(['permission_num' => DB::table('role_permissions')->max('permission_num') + 1, 'role_id' => $duplicateRole, 'name' => $permissionId, 'flag' => $noneFlag, ...stamp(21)]);
    check($access->level(20, 'system.audit') === 'none', 'Conflicting rows in one role must not grant access.');
    DB::table('role_permissions')->where('role_id', $duplicateRole)->where('name', $permissionId)->update(['flag' => $writeFlag]);
    check($access->level(20, 'system.audit') === 'none', 'Identical duplicate rows in one role must not grant access.');
    [$status] = api('PUT', '/api/roles/'.$duplicateRole, ['name' => 'Duplicate', 'permissions' => []], $client, $token);
    check($status === 409 && DB::table('roles')->where('role_id', $duplicateRole)->value('name') === 'Audit administrator', 'Duplicate role permissions must block superuser edits without mutation.');
    [$status, $cleanAuditRole] = api('POST', '/api/roles', ['name' => 'Clean audit', 'scope' => 'global', 'projectId' => null, 'permissions' => ['system.audit' => 'read']], $client, $token);
    check($status === 201, 'A clean role must be available to test independent grants.');
    DB::table('link_users_roles')->insert(['user_id' => 20, 'role_id' => $cleanAuditRole['id'], ...stamp(21)]);
    check($access->level(20, 'system.audit') === 'read', 'A clean role must still grant access when another role has duplicates.');
    DB::table('role_permissions')->where('role_id', $cleanAuditRole['id'])->update(['flag' => 1]);
    check($access->level(20, 'system.audit') === 'none', 'Unknown flags must never grant access.');
    [$status] = api('PUT', '/api/roles/'.$cleanAuditRole['id'], ['name' => 'Invalid flag', 'permissions' => []], $client, $token);
    check($status === 409, 'An unknown existing flag must block role updates.');
    DB::table('enum_list_permissions')->insert(['enum_id' => 99, 'scope' => 1, 'name' => 'SYSTEM.AUDIT']);
    check(! $access->validCatalog('system.audit'), 'Case-variant catalog duplicates must fail consistently across database collations.');
    DB::table('enum_list_permissions')->where('enum_id', 99)->delete();
    DB::table('role_permissions')->where('role_id', $cleanAuditRole['id'])->update(['flag' => $writeFlag]);
    DB::table('enum_list_permissions')->insert(['enum_id' => 99, 'scope' => 1, 'name' => 'legacy.unknown']);
    DB::table('role_permissions')->insert(['permission_num' => DB::table('role_permissions')->max('permission_num') + 1, 'role_id' => $cleanAuditRole['id'], 'name' => 99, 'flag' => $writeFlag, ...stamp(21)]);
    [$status] = api('PUT', '/api/roles/'.$cleanAuditRole['id'], ['name' => 'Unknown code', 'permissions' => []], $client, $token);
    check($status === 409 && DB::table('roles')->where('role_id', $cleanAuditRole['id'])->value('name') === 'Clean audit', 'Unknown permission codes must block role edits without mutation.');

    DB::table('roles')->insert(['role_id' => 900, 'name' => 'Malformed scope', 'scope' => 0, 'project_id' => null, ...stamp(21)]);
    DB::table('link_users_roles')->insert(['user_id' => $createdUser['id'], 'role_id' => 900, ...stamp(21)]);
    $userLinks = DB::table('link_users_roles')->where('user_id', $createdUser['id'])->orderBy('role_id')->get()->toJson();
    [$status] = api('PUT', '/api/users/'.$createdUser['id'].'/roles', ['roleIds' => []], $client, $token);
    check($status === 409 && DB::table('link_users_roles')->where('user_id', $createdUser['id'])->orderBy('role_id')->get()->toJson() === $userLinks, 'Unrepresentable user roles must block replacement even for superusers.');
    DB::table('link_teams_roles')->insert(['team_id' => $createdTeam['id'], 'role_id' => 900, ...stamp(21)]);
    $teamLinks = DB::table('link_teams_roles')->where('team_id', $createdTeam['id'])->orderBy('role_id')->get()->toJson();
    [$status] = api('PUT', '/api/teams/'.$createdTeam['id'], ['name' => 'Unsafe', 'managerId' => '21', 'memberIds' => [], 'roleIds' => []], $client, $token);
    check($status === 409 && DB::table('link_teams_roles')->where('team_id', $createdTeam['id'])->orderBy('role_id')->get()->toJson() === $teamLinks && DB::table('teams')->where('team_id', $createdTeam['id'])->value('name') === 'Editors', 'Unrepresentable team roles must block the whole update.');
    [$status] = api('POST', '/api/users', [...$newUser, 'email' => 'malformed@example.test', 'roleIds' => [900]], $client, $token);
    check($status === 409 && ! DB::table('users')->where('email', 'malformed@example.test')->exists(), 'User creation must reject an unrepresentable role.');
    [$status] = api('PUT', '/api/roles/900', ['name' => 'Malformed', 'permissions' => []], $client, $token);
    check($status === 409, 'Superusers must receive 409 for malformed role scope.');

    DB::table('link_users_roles')->where('user_id', $createdUser['id'])->where('role_id', 900)->delete();
    $userLink = DB::table('link_users_roles')->where('user_id', $createdUser['id'])->first();
    [$status] = api('PUT', '/api/users/'.$createdUser['id'].'/roles', ['roleIds' => [$highRole['id']]], $client, $token);
    check($status === 200 && DB::table('link_users_roles')->where('user_id', $createdUser['id'])->first() == $userLink, 'Unchanged user role links must preserve all metadata.');
    DB::table('link_teams_roles')->where('team_id', $createdTeam['id'])->where('role_id', 900)->delete();
    DB::table('link_teams_users')->insert(['team_id' => $createdTeam['id'], 'user_id' => 20, ...stamp(21)]);
    $teamRoleLink = DB::table('link_teams_roles')->where('team_id', $createdTeam['id'])->first();
    $teamMemberLink = DB::table('link_teams_users')->where('team_id', $createdTeam['id'])->first();
    [$status] = api('PUT', '/api/teams/'.$createdTeam['id'], ['name' => 'Editors', 'managerId' => '21', 'memberIds' => [20], 'roleIds' => [$createdRole['id']]], $client, $token);
    check($status === 200 && DB::table('link_teams_roles')->where('team_id', $createdTeam['id'])->first() == $teamRoleLink && DB::table('link_teams_users')->where('team_id', $createdTeam['id'])->first() == $teamMemberLink, 'Unchanged team role and member links must preserve all metadata.');

    [$status, $hiddenRole] = api('POST', '/api/roles', ['name' => 'Hidden project role', 'scope' => 'project', 'projectId' => 70, 'permissions' => (object) []], $client, $token);
    check($status === 201, 'An empty JSON permissions object must be accepted.');
    DB::table('link_users_roles')->insert(['user_id' => $createdUser['id'], 'role_id' => $hiddenRole['id'], ...stamp(21)]);
    $hiddenUserLinks = DB::table('link_users_roles')->where('user_id', $createdUser['id'])->orderBy('role_id')->get()->toJson();
    [$status] = api('PUT', '/api/users/'.$createdUser['id'].'/roles', ['roleIds' => []], $memberClient, $memberToken);
    check($status === 409 && DB::table('link_users_roles')->where('user_id', $createdUser['id'])->orderBy('role_id')->get()->toJson() === $hiddenUserLinks, 'A manager cannot silently remove a role hidden from the workspace.');
    [$status] = api('PUT', '/api/users/'.$delegatedUser['id'].'/roles', ['roleIds' => [$hiddenRole['id']]], $memberClient, $memberToken);
    check($status === 409 && ! DB::table('link_users_roles')->where('user_id', $delegatedUser['id'])->where('role_id', $hiddenRole['id'])->exists(), 'A manager cannot request a hidden role.');
    [$status] = api('POST', '/api/users', [...$newUser, 'email' => 'hidden-role@example.test', 'roleIds' => [$hiddenRole['id']]], $memberClient, $memberToken);
    check($status === 403 && ! DB::table('users')->where('email', 'hidden-role@example.test')->exists(), 'User creation must not delegate a hidden project role.');
    [$status, $projectOnlyRole] = api('POST', '/api/roles', ['name' => 'Project-only manager', 'scope' => 'project', 'projectId' => 81, 'permissions' => ['project.projects' => 'read', 'project.roles' => 'write']], $client, $token);
    check($status === 201, 'The project-only manager role must be created.');
    [$status, $projectOnlyUser] = api('POST', '/api/users', [...$newUser, 'email' => 'project-only@example.test', 'roleIds' => [$projectOnlyRole['id']]], $client, $token);
    check($status === 201, 'The project-only manager must be created.');
    $projectClient = [];
    [, $projectWorkspace] = api('GET', '/api/workspace', [], $projectClient);
    [$status, $projectLogin] = api('POST', '/api/login', ['email' => 'project-only@example.test', 'password' => $newUser['password']], $projectClient, $projectWorkspace['csrfToken'], '127.0.0.23');
    check($status === 200, 'The project-only manager must authenticate.');
    foreach ([$hiddenRole['id'], $globalRole['id'], '900', '2147483647', 'not-an-id'] as $inaccessibleRole) {
        [$status] = api('PUT', '/api/roles/'.$inaccessibleRole, ['name' => 'Probe', 'permissions' => (object) []], $projectClient, $projectLogin['csrfToken']);
        check($status === 404, 'Project-only role managers receive 404 for inaccessible, malformed and missing roles.');
    }
    $permissionRows = DB::table('role_permissions')->where('role_id', $projectOnlyRole['id'])->orderBy('permission_num')->get()->toJson();
    [$status] = api('PUT', '/api/roles/'.$projectOnlyRole['id'], ['name' => 'Project-only manager', 'permissions' => ['project.projects' => 'read', 'project.roles' => 'write']], $projectClient, $projectLogin['csrfToken']);
    check($status === 200 && DB::table('role_permissions')->where('role_id', $projectOnlyRole['id'])->orderBy('permission_num')->get()->toJson() === $permissionRows, 'Project managers can edit accessible roles without changing unchanged permission metadata.');
    [$status] = api('PUT', '/api/roles/'.$hiddenRole['id'], ['name' => 'Empty object', 'permissions' => (object) []], $client, $token);
    check($status === 200, 'An empty JSON permissions object must also be accepted for role updates.');

    DB::table('users')->where('user_id', 21)->update(['is_superuser' => 0]);
    [$status, $body] = api('GET', '/api/workspace', [], $client);
    check($status === 200 && $body['projects'] === [] && $body['users'] === [], 'Demoted sessions must remain authenticated but lose private data.');
    [$status] = api('POST', '/api/projects', $project, $client, $token);
    check($status === 403, 'Demoted users must not write.');
    DB::table('users')->where('user_id', 21)->update(['is_superuser' => 1]);
    [$status, $body] = api('POST', '/api/logout', [], $client, $token);
    check($status === 200 && $body['csrfToken'] !== $token, 'Logout must invalidate session and rotate CSRF.');
    $token = $body['csrfToken'];
    [$status, $body] = api('GET', '/api/workspace', [], $client);
    check($body['installed'] && $body['user'] === null && $body['projects'] === [] && $body['tasks'] === [] && $body['users'] === [] && $body['activity'] === [] && $body['statuses'] === [], 'Anonymous installed workspace must expose no private arrays.');
    [$status, $body] = api('POST', '/api/login', ['email' => 'member@example.test', 'password' => 'member-password-123'], $client, $token);
    check($status === 200, 'Non-superusers must be able to sign in.');
    $token = $body['csrfToken'];
    [$status, $body] = api('POST', '/api/login', ['email' => $setup['email'], 'password' => $setup['password']], $client, $token);
    check($status === 200 && $body['csrfToken'] !== $token, 'Login must verify stored hash and rotate CSRF.');
    $oldToken = $token;
    $token = $body['csrfToken'];
    [$status] = api('POST', '/api/projects', $project, $client, $oldToken);
    check($status === 419, 'Pre-login CSRF token must be invalid after login.');
    for ($attempt = 0; $attempt < 6; $attempt++) {
        [$status] = api('POST', '/api/login', ['email' => 'nobody@example.test', 'password' => 'wrong'], $client, $token, '203.0.113.55');
    }
    check($status === 429, 'Login must be throttled.');
    for ($attempt = 0; $attempt < 4; $attempt++) {
        [$status] = api('POST', '/api/setup', $setup, $client, $token, '203.0.113.56');
    }
    check($status === 429, 'Setup must have a low throttle.');

    foreach (['/login' => '/#/login', '/home' => '/#/dashboard'] as $path => $location) {
        $response = $kernel->handle(Request::create($path));
        check($response->isRedirect() && str_ends_with($response->headers->get('Location'), $location), 'Existing page redirect must be retained: '.$path);
    }
    check($application->make('router')->getRoutes()->match(Request::create('/'))->getAction('uses') instanceof Closure, 'Root workspace view route must remain registered.');
    $migration->down();
    check(Schema::getTableListing() === $tables && DB::table('projects')->count() === $projectCount, 'Migration rollback must leave every native table and row intact.');
    check(count(array_filter($tables, fn ($table) => str_starts_with($table, 'workspace_'))) === 0, 'Integration fixture must work without any supplemental workspace tables.');
    fwrite(STDOUT, "PASS: {$checks} backend integration checks.\n");
} catch (Throwable $exception) {
    fwrite(STDERR, 'FAIL: '.$exception->getMessage()."\n".$exception->getTraceAsString()."\n");
    $exitCode = 1;
} finally {
    Carbon::setTestNow();
    \Illuminate\Support\Facades\Log::channel('single')->getLogger()->close();
    foreach (new DirectoryIterator($temporary) as $file) {
        if ($file->isFile()) {
            unlink($file->getPathname());
        }
    }
    rmdir($temporary);
}

exit($exitCode);