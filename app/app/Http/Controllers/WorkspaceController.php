<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RequireWorkspaceSuperuser;
use App\Services\WorkspaceStore;
use App\Services\WorkspaceAccess;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WorkspaceController
{
    public function __construct(private WorkspaceStore $store, private WorkspaceAccess $access) {}

    public function workspace(Request $request): JsonResponse
    {
        $installed = DB::table('users')->where('is_superuser', 1)->exists();
        $result = [
            'installed' => $installed,
            'csrfToken' => $request->session()->token(),
            'workspace' => config('app.name', 'Workspace'),
            'user' => null,
            'projects' => [],
            'tasks' => [],
            'users' => [],
            'activity' => [],
            'statuses' => [],
            'roles' => [],
            'teams' => [],
            'capabilities' => ['system' => [], 'projects' => []],
        ];
        if ($request->session()->has('workspace_user_id')) {
            (new RequireWorkspaceSuperuser)->handle($request, fn () => response()->noContent());
            $user = $request->attributes->get('workspace_user');
            $actor = (int) $user->user_id;
            $superuser = (int) $user->is_superuser === 1;
            $result['user'] = ['id' => (string) $user->user_id, 'name' => $this->store->displayName($user), 'email' => $user->email, 'isSuperuser' => $superuser];
            foreach (WorkspaceAccess::CODES as $code) {
                if (str_starts_with($code, 'system.')) {
                    $result['capabilities']['system'][$code] = $this->access->level($actor, $code);
                }
            }
            $projectIds = [];
            $taskProjectIds = [];
            foreach (DB::table('projects')->pluck('project_id') as $projectId) {
                $levels = [];
                foreach (WorkspaceAccess::CODES as $code) {
                    if (str_starts_with($code, 'project.')) {
                        $levels[$code] = $this->access->level($actor, $code, (int) $projectId);
                    }
                }
                if ($levels['project.projects'] !== 'none') {
                    $projectIds[] = (int) $projectId;
                    $result['capabilities']['projects'][(string) $projectId] = $levels;
                    if ($levels['project.tasks'] !== 'none') {
                        $taskProjectIds[] = (int) $projectId;
                    }
                }
            }
            $canUsers = $this->access->allows($actor, 'system.users', 'read');
            $canTeams = $this->access->allows($actor, 'system.teams', 'read');
            $canRoles = $this->access->allows($actor, 'system.roles', 'read');
            $users = DB::table('users')->select('user_id', 'first_name', 'last_name', 'email', 'is_superuser')->orderBy('user_id')->get()->keyBy('user_id');
            if ($canUsers) {
                $result['users'] = $users->map(fn ($person) => ['id' => (string) $person->user_id, 'name' => $this->store->displayName($person), 'firstName' => $person->first_name, 'lastName' => $person->last_name, 'email' => $person->email, 'isSuperuser' => (int) $person->is_superuser === 1])->values()->all();
            }
            $result['statuses'] = array_values(array_filter($this->store->statuses(), fn ($status) => count($taskProjectIds) > 0 && ($status['projectId'] === null || in_array((int) $status['projectId'], $taskProjectIds, true))));
            $tasks = collect($this->store->tasks($canUsers ? $users : collect(), $taskProjectIds, $canUsers, $canRoles, $canTeams && $canUsers && $canRoles, $result['capabilities']['projects']));
            $result['tasks'] = $tasks->all();
            $result['projects'] = DB::table('projects')->whereIn('project_id', $projectIds)->orderBy('project_id')->get()->map(function ($project) use ($tasks, $users, $canUsers): array {
                $memberIds = $tasks->where('projectId', (string) $project->project_id)->pluck('assigneeIds')->flatten()->push($project->created_by_id)->unique();

                return [
                    'id' => (string) $project->project_id,
                    'name' => $project->name,
                    'description' => $project->description ?? '',
                    'deadline' => Carbon::parse($project->deadline)->format('Y-m-d'),
                    'color' => ((int) $project->project_id % 2 === 0) ? 'blue' : 'teal',
                    'members' => $canUsers ? $memberIds->map(fn ($id) => $users->has($id) ? $this->store->displayName($users->get($id)) : null)->filter()->unique()->values()->all() : [],
                ];
            })->all();
            if ($canRoles) {
                $result['roles'] = $this->store->roleRows($actor, $this->access);
                if ($canUsers) {
                    $visibleRoles = array_column($result['roles'], 'id');
                    foreach ($result['users'] as &$person) {
                        $person['roleIds'] = DB::table('link_users_roles')->where('user_id', $person['id'])->whereIn('role_id', $visibleRoles)->pluck('role_id')->map(fn ($id) => (string) $id)->all();
                    }
                    unset($person);
                }
            }
            if ($canTeams && $canUsers && $canRoles) {
                $visibleRoles = array_column($result['roles'], 'id');
                $result['teams'] = $this->store->teamRows($visibleRoles);
            }
            if ($this->access->allows($actor, 'system.audit', 'read') && $canUsers) {
                $result['activity'] = array_values(array_filter($this->store->activityRows(), function ($event) use ($superuser, $taskProjectIds): bool {
                    if ($superuser) {
                        return true;
                    }
                    if (count($event['references']) === 0) {
                        return false;
                    }
                    foreach ($event['references'] as $reference) {
                        if ($reference['project_id'] === null || ! in_array((int) $reference['project_id'], $taskProjectIds, true)
                            || $reference['user_id'] !== null || $reference['role_id'] !== null || $reference['team_id'] !== null
                            || $reference['comment_id'] !== null || $reference['status_id'] !== null || $reference['permission_num'] !== null) {
                            return false;
                        }
                    }
                    return true;
                }));
            }
        }

        $result['capabilities']['system'] = (object) $result['capabilities']['system'];
        $result['capabilities']['projects'] = (object) $result['capabilities']['projects'];
        return response()->json($result)->header('Cache-Control', 'no-store, private');
    }

    public function setup(Request $request): JsonResponse
    {
        abort_if(DB::table('users')->where('is_superuser', 1)->exists(), 409, 'Setup is disabled because a superuser already exists.');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:201'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:12', 'max:72', 'confirmed'],
        ]);
        $parts = preg_split('/\s+/u', trim($data['name']), 2);
        $firstName = $parts[0];
        $lastName = $parts[1] ?? '';
        if (mb_strlen($firstName) > 100 || mb_strlen($lastName) > 100) {
            throw ValidationException::withMessages(['name' => 'First and last names must each be at most 100 characters.']);
        }
        if (strlen($data['password']) > 72) {
            throw ValidationException::withMessages(['password' => 'The password must not exceed 72 bytes.']);
        }
        $passwordHash = Hash::make($data['password']);
        $userId = $this->store->transaction(function () use ($data, $firstName, $lastName, $passwordHash): int {
            abort_if(DB::table('users')->where('is_superuser', 1)->lockForUpdate()->first(), 409, 'Setup is disabled because a superuser already exists.');
            if (DB::table('users')->where('email', $data['email'])->exists()) {
                throw ValidationException::withMessages(['email' => 'The email has already been taken.']);
            }
            $userId = $this->store->nextId('users');
            DB::table('users')->insert([
                'user_id' => $userId,
                'is_superuser' => 1,
                'email' => $data['email'],
                'first_name' => $firstName,
                'last_name' => $lastName,
                'password' => $passwordHash,
                'last_login' => now(),
                ...$this->creationFields($userId),
            ]);
            $this->store->activity($userId, null, 'workspace.setup');

            return $userId;
        });

        return $this->authenticate($request, $userId);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255'], 'password' => ['required', 'string', 'max:4096']]);
        $user = DB::table('users')->where('email', $data['email'])->first();
        $valid = $user && in_array(password_get_info($user->password)['algoName'], ['bcrypt', 'argon2i', 'argon2id'], true)
            && password_verify($data['password'], $user->password);
        if (! $valid) {
            throw ValidationException::withMessages(['email' => 'The provided credentials are incorrect.']);
        }
        $this->store->transaction(function () use ($user): void {
            $current = DB::table('users')->where('user_id', $user->user_id)->lockForUpdate()->first();
            abort_unless($current && hash_equals($user->password, $current->password), 403, 'Account changed. Please sign in again.');
            DB::table('users')->where('user_id', $user->user_id)->update(['last_login' => now()]);
            $this->store->activity((int) $user->user_id, null, 'session.login');
        });

        return $this->authenticate($request, (int) $user->user_id);
    }

    public function logout(Request $request): JsonResponse
    {
        $this->store->transaction(function () use ($request): void {
            $this->store->activity($this->actorId($request), null, 'session.logout');
        });
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['ok' => true, 'csrfToken' => $request->session()->token()]);
    }

    public function createProject(Request $request): JsonResponse
    {
        $this->access->require($this->actorId($request), 'system.projects', 'write');
        $data = $request->validate($this->baseRules());
        $projectId = $this->store->transaction(function () use ($request, $data): int {
            $this->access->require($this->actorId($request), 'system.projects', 'write');
            $projectId = $this->store->nextId('projects');
            DB::table('projects')->insert(['project_id' => $projectId, ...$data, ...$this->creationFields($this->actorId($request))]);
            $this->store->activity($this->actorId($request), $projectId, 'project.created');

            return $projectId;
        });

        return response()->json(['id' => (string) $projectId], 201);
    }

    public function createTask(Request $request, string $project): JsonResponse
    {
        $this->requireTaskWrite($request, $project, []);
        $this->requireTaskWrite($request, $project, $request->only(['assigneeIds', 'teamIds']));
        $data = $request->validate($this->taskRules($project));
        $taskId = $this->store->transaction(function () use ($request, $project, $data): int {
            $this->requireTaskWrite($request, $project, $data);
            abort_unless(DB::table('projects')->where('project_id', $project)->lockForUpdate()->first(), 404);
            $taskId = $this->store->nextId('tasks');
            DB::table('tasks')->insert([
                'task_id' => $taskId, 'project_id' => (int) $project,
                'name' => $data['name'], 'description' => $data['description'] ?? null, 'deadline' => $data['deadline'],
                ...$this->creationFields($this->actorId($request)),
            ]);
            $this->store->saveStatus($project, (string) $taskId, $data['statusId'], $this->actorId($request));
            $this->store->saveAssignees($project, (string) $taskId, $data['assigneeIds'], $this->actorId($request));
            if (array_key_exists('teamIds', $data)) {
                $this->store->saveTeams($project, (string) $taskId, $data['teamIds'], $this->actorId($request));
            }
            $this->store->activity($this->actorId($request), (int) $project, 'task.created', $taskId);

            return $taskId;
        });

        return response()->json(['id' => ((int) $project).':'.$taskId], 201);
    }

    public function updateTask(Request $request, string $project, string $task): JsonResponse
    {
        $this->requireTaskWrite($request, $project, []);
        $this->requireTaskWrite($request, $project, $request->only(['assigneeIds', 'teamIds']));
        $data = $request->validate($this->taskRules($project));
        $this->store->transaction(function () use ($request, $project, $task, $data): void {
            $this->requireTaskWrite($request, $project, $data);
            $this->findTask($project, $task);
            DB::table('tasks')->where('project_id', $project)->where('task_id', $task)->update([
                'name' => $data['name'], 'description' => $data['description'] ?? null, 'deadline' => $data['deadline'],
                'modified_by_id' => $this->actorId($request), 'modified_on' => now(),
            ]);
            $this->store->saveStatus($project, $task, $data['statusId'], $this->actorId($request), true);
            if ($this->access->allows($this->actorId($request), 'system.users', 'read')) {
                $this->store->saveAssignees($project, $task, $data['assigneeIds'], $this->actorId($request));
            }
            if (array_key_exists('teamIds', $data) && $this->canEditTaskTeams($this->actorId($request), (int) $project)) {
                $this->store->saveTeams($project, $task, $data['teamIds'], $this->actorId($request));
            }
            $this->store->activity($this->actorId($request), (int) $project, 'task.updated', (int) $task);
        });

        return response()->json(['ok' => true]);
    }

    public function updateStatus(Request $request, string $project, string $task): JsonResponse
    {
        $this->requireTaskWrite($request, $project, []);
        $data = $request->validate(['statusId' => $this->taskRules($project)['statusId']]);
        $this->store->transaction(function () use ($request, $project, $task, $data): void {
            $this->requireTaskWrite($request, $project, []);
            $this->findTask($project, $task);
            $this->store->saveStatus($project, $task, $data['statusId'], $this->actorId($request));
            DB::table('tasks')->where('project_id', $project)->where('task_id', $task)->update([
                'modified_by_id' => $this->actorId($request), 'modified_on' => now(),
            ]);
            $this->store->activity($this->actorId($request), (int) $project, 'task.status', (int) $task);
        });

        return response()->json(['ok' => true]);
    }

    private function authenticate(Request $request, int $userId): JsonResponse
    {
        $request->session()->regenerate(true);
        $request->session()->put('workspace_user_id', $userId);
        $request->session()->regenerateToken();

        return response()->json(['ok' => true, 'csrfToken' => $request->session()->token()]);
    }

    private function requireTaskWrite(Request $request, string $project, array $data): void
    {
        $actor = $this->actorId($request);
        $this->access->require($actor, 'project.projects', 'read', (int) $project);
        $this->access->require($actor, 'project.tasks', 'write', (int) $project);
        if (! empty($data['assigneeIds'])) {
            $this->access->require($actor, 'system.users', 'read');
        }
        if (! empty($data['teamIds'])) {
            abort_unless($this->canEditTaskTeams($actor, (int) $project), 403, 'Team visibility and project team write access are required to edit team assignments.');
        }
    }

    private function canEditTaskTeams(int $actor, int $project): bool
    {
        return $this->access->allows($actor, 'system.users', 'read')
            && $this->access->allows($actor, 'system.roles', 'read')
            && $this->access->allows($actor, 'system.teams', 'read')
            && $this->access->allows($actor, 'project.teams', 'write', $project);
    }

    private function baseRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:255'],
            'deadline' => ['required', 'date_format:Y-m-d'],
        ];
    }

    private function taskRules(string $project): array
    {
        return [
            ...$this->baseRules(),
            'assigneeIds' => ['present', 'array'],
            'assigneeIds.*' => ['required', 'integer', 'distinct', 'min:0', 'max:2147483647', Rule::exists('users', 'user_id')],
            'teamIds' => ['sometimes', 'array'],
            'teamIds.*' => ['required', 'integer', 'distinct', 'min:0', 'max:2147483647', Rule::exists('teams', 'team_id')],
            'statusId' => ['present', 'nullable', 'integer', 'min:0', 'max:2147483647', Rule::exists('statuses', 'status_id')->where(fn ($query) => $query->where(fn ($scope) => $scope->whereNull('project_id')->orWhere('project_id', $project)))],
            'priority' => ['prohibited'],
            'status' => ['prohibited'],
            'assigneeId' => ['prohibited'],
        ];
    }

    private function creationFields(int $userId): array
    {
        $now = now();

        return ['created_by_id' => $userId, 'modified_by_id' => $userId, 'created_on' => $now, 'modified_on' => $now];
    }

    private function actorId(Request $request): int
    {
        return (int) $request->attributes->get('workspace_user')->user_id;
    }

    private function findTask(string $project, string $task): object
    {
        $record = DB::table('tasks')->where('project_id', $project)->where('task_id', $task)->lockForUpdate()->first();
        abort_unless($record, 404, 'Task not found in this project.');

        return $record;
    }
}