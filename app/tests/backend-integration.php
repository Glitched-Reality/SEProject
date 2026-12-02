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

    DB::table('roles')->insert(['role_id' => 4, 'name' => 'Reviewer', 'project_id' => 81, 'scope' => 3, ...stamp(21)]);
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

    DB::table('users')->where('user_id', 21)->update(['is_superuser' => 0]);
    [$status] = api('GET', '/api/workspace', [], $client);
    check($status === 403, 'Sessions must recheck current DB superuser status.');
    [$status] = api('POST', '/api/projects', $project, $client, $token);
    check($status === 403, 'Demoted users must not write.');
    DB::table('users')->where('user_id', 21)->update(['is_superuser' => 1]);
    [$status, $body] = api('POST', '/api/logout', [], $client, $token);
    check($status === 200 && $body['csrfToken'] !== $token, 'Logout must invalidate session and rotate CSRF.');
    $token = $body['csrfToken'];
    [$status, $body] = api('GET', '/api/workspace', [], $client);
    check($body['installed'] && $body['user'] === null && $body['projects'] === [] && $body['tasks'] === [] && $body['users'] === [] && $body['activity'] === [] && $body['statuses'] === [], 'Anonymous installed workspace must expose no private arrays.');
    [$status] = api('POST', '/api/login', ['email' => 'member@example.test', 'password' => 'member-password-123'], $client, $token);
    check($status === 403, 'Initial feature must explicitly reject non-superuser login.');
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
    foreach (glob($temporary.'/*') ?: [] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    rmdir($temporary);
}

exit($exitCode);