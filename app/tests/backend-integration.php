<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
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
config([
    'session.files' => $temporary,
    'session.secure' => false,
    'cache.default' => 'array',
    'logging.default' => 'single',
    'logging.channels.single' => ['driver' => 'single', 'path' => $temporary.'/test.log', 'level' => 'error'],
]);

$checks = 0;
$exitCode = 0;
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
    global $application, $kernel;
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
    $missingCoreRejected = false;
    try {
        $migration->up();
    } catch (RuntimeException $exception) {
        $missingCoreRejected = str_contains($exception->getMessage(), 'Import private/');
    }
    check($missingCoreRejected && ! Schema::hasTable('workspace_settings'), 'Migration must fail before changing an unimported database.');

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
    DB::table('users')->insert([
        'user_id' => 20, 'is_superuser' => 0, 'email' => 'member@example.test',
        'first_name' => 'Existing', 'last_name' => 'Member', 'password' => password_hash('member-password-123', PASSWORD_BCRYPT), ...stamp(20),
    ]);
    $migration->up();
    check(DB::table('users')->count() === 1, 'Migration must preserve existing users.');

    $client = [];
    [$status, $body] = api('GET', '/api/workspace', [], $client);
    check($status === 200 && $body['installed'] === false && $body['workspace'] === 'Test Workspace', 'Workspace must use APP_NAME before setup.');
    $token = $body['csrfToken'];
    check(is_string($token) && $token !== '' && $body['users'] === [], 'Anonymous workspace must include CSRF but no users.');
    [$status] = api('POST', '/api/projects', [], $client, $token);
    check($status === 401, 'Anonymous mutations must require authentication.');

    $setup = ['workspace' => 'Engineering', 'name' => 'Test Admin', 'email' => 'admin@example.test', 'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123'];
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
    [$status] = api('POST', '/api/setup', $setup, $client, $token, '127.0.0.3');
    check($status === 409 && DB::table('users')->where('is_superuser', 1)->count() === 1, 'Setup must not create another superuser.');

    foreach ([70, 80] as $projectId) {
        DB::table('projects')->insert(['project_id' => $projectId, 'name' => 'Imported '.$projectId, 'description' => null, 'deadline' => '2026-12-20', ...stamp(21)]);
        DB::table('tasks')->insert(['project_id' => $projectId, 'task_id' => 7, 'name' => 'Original '.$projectId, 'description' => null, 'deadline' => '2026-12-19', ...stamp(21)]);
    }
    [$status, $body] = api('GET', '/api/workspace', [], $client);
    check($status === 200 && $body['workspace'] === 'Engineering' && count($body['users']) === 2, 'Authenticated workspace must return real persisted data.');
    check(! str_contains(json_encode($body), 'password'), 'Workspace must not expose password fields or hashes.');
    $tasks = array_column($body['tasks'], null, 'id');
    check(isset($tasks['70:7'], $tasks['80:7']), 'Composite task IDs must be stable and distinct.');
    check($tasks['70:7']['status'] === 'Not Started' && $tasks['70:7']['priority'] === 'Medium' && $tasks['70:7']['assigneeId'] === '', 'Imported tasks must have truthful metadata defaults.');

    $project = ['name' => 'New Project', 'description' => 'Native persistence', 'deadline' => '2026-12-22'];
    [$status, $body] = api('POST', '/api/projects', $project, $client, $token);
    check($status === 201 && $body['id'] === '81' && DB::table('projects')->where('project_id', 81)->exists(), 'Project IDs must allocate above imported maxima.');
    [$status] = api('POST', '/api/projects', [...$project, 'description' => str_repeat('a', 256)], $client, $token);
    check($status === 422, 'Description must fit native varchar(255).');
    [$status] = api('POST', '/api/projects', [...$project, 'deadline' => null], $client, $token);
    check($status === 422, 'Native deadline must be required.');
    [$status] = api('POST', '/api/projects', [...$project, 'deadline' => '12/22/2026'], $client, $token);
    check($status === 422, 'Deadline must use Y-m-d.');

    $task = ['name' => 'New Task', 'description' => 'Task persistence', 'deadline' => '2026-12-21', 'assigneeId' => '20', 'priority' => 'High', 'status' => 'In Progress'];
    [$status, $body] = api('POST', '/api/projects/81/tasks', $task, $client, $token);
    check($status === 201 && $body['id'] === '81:8' && DB::table('tasks')->where('task_id', 8)->where('project_id', 81)->exists(), 'Task IDs must allocate above imported maxima and persist natively.');
    foreach (['Existing Member', '9999'] as $badAssignee) {
        [$status] = api('POST', '/api/projects/81/tasks', [...$task, 'assigneeId' => $badAssignee], $client, $token);
        check($status === 422, 'Assignee must be an existing numeric user ID.');
    }
    [$status] = api('POST', '/api/projects/81/tasks', [...$task, 'status' => 'Fake'], $client, $token);
    check($status === 422, 'Only canonical status values may persist.');
    [$status] = api('POST', '/api/projects/81/tasks', [...$task, 'priority' => 'Urgent'], $client, $token);
    check($status === 422, 'Only canonical priority values may persist.');
    [$status] = api('PATCH', '/api/projects/70/tasks/7/status', ['status' => 'Completed'], $client, $token);
    check($status === 200, 'Status mutation should accept a scoped native task ID.');
    [$status] = api('PUT', '/api/projects/80/tasks/7', [...$task, 'name' => 'Edited Task', 'assigneeId' => null], $client, $token);
    check($status === 200 && DB::table('tasks')->where('project_id', 80)->where('task_id', 7)->value('name') === 'Edited Task', 'PUT must persist native task fields.');
    check(DB::table('tasks')->where('project_id', 70)->where('task_id', 7)->value('name') === 'Original 70', 'PUT must not mutate the same task ID in another project.');
    [$status] = api('PATCH', '/api/projects/81/tasks/7/status', ['status' => 'Completed'], $client, $token);
    check($status === 404, 'Cross-project task lookup must fail.');
    [$status, $body] = api('GET', '/api/workspace', [], $client);
    $tasks = array_column($body['tasks'], null, 'id');
    check($tasks['70:7']['status'] === 'Completed' && $tasks['80:7']['status'] === 'In Progress', 'Task statuses must be scoped by both keys.');
    check($tasks['81:8']['assignee'] === 'Existing Member' && $tasks['81:8']['assigneeId'] === '20' && $tasks['80:7']['assigneeId'] === '', 'Assignees must round-trip as IDs and real display names.');
    check(count($body['activity']) >= 5 && isset($body['activity'][0]['at'], $body['activity'][0]['user']), 'Activity must be durable and serialized.');

    $projectCount = DB::table('projects')->count();
    $activityCount = DB::table('workspace_activity')->count();
    $sequence = DB::table('workspace_id_sequences')->where('name', 'projects')->value('last_id');
    DB::unprepared("CREATE TRIGGER reject_test_activity BEFORE INSERT ON workspace_activity BEGIN SELECT RAISE(FAIL, 'test audit failure'); END");
    [$status] = api('POST', '/api/projects', $project, $client, $token);
    check($status === 500, 'Injected audit failure must abort mutation.');
    check(DB::table('projects')->count() === $projectCount && DB::table('workspace_activity')->count() === $activityCount && DB::table('workspace_id_sequences')->where('name', 'projects')->value('last_id') === $sequence, 'Core write, sequence and audit must roll back together.');
    DB::unprepared('DROP TRIGGER reject_test_activity');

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
    check($body['installed'] && $body['user'] === null && $body['projects'] === [] && $body['tasks'] === [] && $body['users'] === [] && $body['activity'] === [], 'Anonymous installed workspace must expose no private arrays.');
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
    check(Schema::hasTable('users') && Schema::hasTable('projects') && Schema::hasTable('tasks') && DB::table('projects')->count() === $projectCount, 'Migration rollback must leave all core tables and rows intact.');
    fwrite(STDOUT, "PASS: {$checks} backend integration checks.\n");
} catch (Throwable $exception) {
    fwrite(STDERR, 'FAIL: '.$exception->getMessage()."\n".$exception->getTraceAsString()."\n");
    $exitCode = 1;
} finally {
    foreach (glob($temporary.'/*') ?: [] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    rmdir($temporary);
}

exit($exitCode);