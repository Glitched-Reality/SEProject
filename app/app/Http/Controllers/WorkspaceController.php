<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RequireWorkspaceSuperuser;
use App\Services\WorkspaceStore;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WorkspaceController
{
    public function __construct(private WorkspaceStore $store) {}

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
        ];
        if ($request->session()->has('workspace_user_id')) {
            (new RequireWorkspaceSuperuser)->handle($request, fn () => response()->noContent());
            $user = $request->attributes->get('workspace_user');
            $result['user'] = ['id' => (string) $user->user_id, 'name' => $this->store->displayName($user), 'email' => $user->email];
            $users = DB::table('users')->select('user_id', 'first_name', 'last_name')->orderBy('user_id')->get()->keyBy('user_id');
            $result['users'] = $users->map(fn ($person) => ['id' => (string) $person->user_id, 'name' => $this->store->displayName($person)])->values()->all();
            $result['statuses'] = $this->store->statuses();
            $tasks = collect($this->store->tasks($users));
            $result['tasks'] = $tasks->all();
            $result['projects'] = DB::table('projects')->orderBy('project_id')->get()->map(function ($project) use ($tasks, $users): array {
                $memberIds = $tasks->where('projectId', (string) $project->project_id)->pluck('assigneeIds')->flatten()->push($project->created_by_id)->unique();

                return [
                    'id' => (string) $project->project_id,
                    'name' => $project->name,
                    'description' => $project->description ?? '',
                    'deadline' => Carbon::parse($project->deadline)->format('Y-m-d'),
                    'color' => ((int) $project->project_id % 2 === 0) ? 'blue' : 'teal',
                    'members' => $memberIds->map(fn ($id) => $users->has($id) ? $this->store->displayName($users->get($id)) : null)->filter()->unique()->values()->all(),
                ];
            })->all();
            $result['activity'] = $this->store->activityRows();
        }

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
        abort_unless((int) $user->is_superuser === 1, 403, 'Only superusers can use this workspace.');
        $this->store->transaction(function () use ($user): void {
            $current = DB::table('users')->where('user_id', $user->user_id)->lockForUpdate()->first();
            abort_unless($current && (int) $current->is_superuser === 1 && hash_equals($user->password, $current->password), 403, 'Account changed. Please sign in again.');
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
        $data = $request->validate($this->baseRules());
        $projectId = $this->store->transaction(function () use ($request, $data): int {
            $projectId = $this->store->nextId('projects');
            DB::table('projects')->insert(['project_id' => $projectId, ...$data, ...$this->creationFields($this->actorId($request))]);
            $this->store->activity($this->actorId($request), $projectId, 'project.created');

            return $projectId;
        });

        return response()->json(['id' => (string) $projectId], 201);
    }

    public function createTask(Request $request, string $project): JsonResponse
    {
        $data = $request->validate($this->taskRules());
        $taskId = $this->store->transaction(function () use ($request, $project, $data): int {
            abort_unless(DB::table('projects')->where('project_id', $project)->lockForUpdate()->first(), 404);
            $taskId = $this->store->nextId('tasks');
            DB::table('tasks')->insert([
                'task_id' => $taskId, 'project_id' => (int) $project,
                'name' => $data['name'], 'description' => $data['description'] ?? null, 'deadline' => $data['deadline'],
                ...$this->creationFields($this->actorId($request)),
            ]);
            $this->store->saveStatus($project, (string) $taskId, $data['statusId'], $this->actorId($request));
            $this->store->saveAssignees($project, (string) $taskId, $data['assigneeIds'], $this->actorId($request));
            $this->store->activity($this->actorId($request), (int) $project, 'task.created', $taskId);

            return $taskId;
        });

        return response()->json(['id' => ((int) $project).':'.$taskId], 201);
    }

    public function updateTask(Request $request, string $project, string $task): JsonResponse
    {
        $data = $request->validate($this->taskRules());
        $this->store->transaction(function () use ($request, $project, $task, $data): void {
            $this->findTask($project, $task);
            DB::table('tasks')->where('project_id', $project)->where('task_id', $task)->update([
                'name' => $data['name'], 'description' => $data['description'] ?? null, 'deadline' => $data['deadline'],
                'modified_by_id' => $this->actorId($request), 'modified_on' => now(),
            ]);
            $this->store->saveStatus($project, $task, $data['statusId'], $this->actorId($request), true);
            $this->store->saveAssignees($project, $task, $data['assigneeIds'], $this->actorId($request));
            $this->store->activity($this->actorId($request), (int) $project, 'task.updated', (int) $task);
        });

        return response()->json(['ok' => true]);
    }

    public function updateStatus(Request $request, string $project, string $task): JsonResponse
    {
        $data = $request->validate(['statusId' => $this->taskRules()['statusId']]);
        $this->store->transaction(function () use ($request, $project, $task, $data): void {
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

    private function baseRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:255'],
            'deadline' => ['required', 'date_format:Y-m-d'],
        ];
    }

    private function taskRules(): array
    {
        return [
            ...$this->baseRules(),
            'assigneeIds' => ['present', 'array'],
            'assigneeIds.*' => ['required', 'integer', 'distinct', 'min:0', 'max:2147483647', Rule::exists('users', 'user_id')],
            'statusId' => ['present', 'nullable', 'integer', 'min:0', 'max:2147483647', Rule::exists('statuses', 'status_id')],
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