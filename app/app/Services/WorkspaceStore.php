<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WorkspaceStore
{
    private bool $writing = false;

    public function transaction(callable $callback): mixed
    {
        $connection = DB::connection();
        if ($this->writing || $connection->transactionLevel() !== 0) {
            throw new \LogicException('The native write wrapper must own the outermost transaction.');
        }
        $driver = $connection->getDriverName();
        $lock = 'native:'.substr(hash('sha256', $connection->getDatabaseName()), 0, 56);
        if ($driver === 'mysql') {
            $result = $connection->selectOne('SELECT GET_LOCK(?, 10) AS acquired', [$lock], false);
            abort_unless((int) $result->acquired === 1, 409, 'Database is busy. Please retry.');
        } elseif ($driver !== 'sqlite' || ! app()->bound('native.fixture')) {
            throw new \RuntimeException('Native writes require MySQL/MariaDB.');
        }
        try {
            $this->writing = true;

            return $connection->transaction($callback);
        } finally {
            $this->writing = false;
            if ($driver === 'mysql') {
                $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lock], false);
            }
        }
    }

    public function nextId(string $table): int
    {
        if (! $this->writing || DB::connection()->transactionLevel() < 1) {
            throw new \LogicException('ID allocation requires the native write transaction.');
        }
        $column = match ($table) {
            'users' => 'user_id',
            'projects' => 'project_id',
            'roles' => 'role_id',
            'teams' => 'team_id',
            'role_permissions' => 'permission_num',
            'tasks' => 'task_id',
            'enum_audit_reasons', 'enum_audit_reference_types' => 'enum_id',
            'link_tasks_users_roles_teams' => 'task_link_num',
            'link_audit_log_all' => 'audit_link_num',
        };
        $maximum = (int) (DB::table($table)->max($column) ?? 0);
        $next = max(0, $maximum) + 1;
        abort_if($next > 2147483647, 409, 'The core integer ID space is exhausted.');

        return $next;
    }

    private function enumId(string $table, string $name): int
    {
        $existing = DB::table($table)->where('name', $name)->orderBy('enum_id')->value('enum_id');
        if ($existing !== null) {
            return (int) $existing;
        }
        $id = $this->nextId($table);
        DB::table($table)->insert(['enum_id' => $id, 'name' => $name]);

        return $id;
    }

    public function activity(int $userId, ?int $projectId, string $action, ?int $taskId = null, ?string $entity = null, ?int $entityId = null): void
    {
        if (! $this->writing || DB::connection()->transactionLevel() < 1) {
            throw new \LogicException('Audit writes require the native write transaction.');
        }
        $time = DB::connection()->getDriverName() === 'mysql'
            ? DB::connection()->selectOne('SELECT CURRENT_TIMESTAMP AS audit_time', [], false)->audit_time
            : now()->format('Y-m-d H:i:s');
        abort_if(DB::table('audit_log')->where('time_logged', $time)->where('user_id', $userId)->exists(), 409, 'Another action was recorded this second. Please retry.');
        DB::table('audit_log')->insert(['time_logged' => $time, 'user_id' => $userId, 'audit_reason' => $this->enumId('enum_audit_reasons', $action)]);
        $type = $entity ?? ($taskId !== null ? 'tasks' : ($projectId !== null ? 'projects' : 'users'));
        DB::table('link_audit_log_all')->insert([
            'audit_link_num' => $this->nextId('link_audit_log_all'),
            'time_logged' => $time, 'creator_user_id' => $userId,
            'reference_type' => $this->enumId('enum_audit_reference_types', $type),
            'user_id' => $entity === 'users' ? $entityId : ($entity === null && $projectId === null ? $userId : null),
            'project_id' => $projectId, 'task_id' => $taskId,
            'role_id' => $entity === 'roles' ? $entityId : null,
            'team_id' => $entity === 'teams' ? $entityId : null,
        ]);
    }

    public function statuses(): array
    {
        return DB::table('statuses as status')->leftJoin('enum_scopes as scope', 'status.scope', '=', 'scope.enum_id')
            ->select('status.*', 'scope.name as scope_name')->orderBy('status.status_id')->get()->map(fn ($status) => [
                'id' => (string) $status->status_id, 'name' => $status->name,
                'projectId' => $status->project_id === null ? null : (string) $status->project_id,
                'scope' => $status->scope_name,
            ])->all();
    }

    public function tasks(Collection $users, array $projectIds, bool $canUsers, bool $canRoles, bool $canTeams, array $capabilities): array
    {
        $tasks = DB::table('tasks')->whereIn('project_id', $projectIds)->orderBy('project_id')->orderBy('task_id')->get();
        $counts = DB::table('tasks')->select('task_id')->get()->countBy('task_id');
        $statuses = DB::table('statuses')->get()->keyBy('status_id');
        $statusLinks = DB::table('link_tasks_statuses')->get()->groupBy('task_id');
        $assignments = DB::table('link_tasks_users_roles_teams as assignment')
            ->leftJoin('roles as role', 'assignment.role_id', '=', 'role.role_id')
            ->leftJoin('teams as team', 'assignment.team_id', '=', 'team.team_id')
            ->select('assignment.*', 'role.name as role_name', 'role.scope as role_scope', 'role.project_id as role_project_id', 'team.name as team_name')
            ->orderBy('assignment.task_link_num')->get()->groupBy(fn ($link) => $link->project_id.':'.$link->task_id);

        return $tasks->map(function ($task) use ($users, $counts, $statuses, $statusLinks, $assignments, $canUsers, $canRoles, $canTeams, $capabilities): array {
            $links = $statusLinks->get($task->task_id, collect());
            $status = $links->count() === 1 ? $statuses->get($links->first()->status_id) : null;
            $ambiguous = $counts->get($task->task_id) > 1 || $links->count() > 1
                || ($links->isNotEmpty() && (! $status || ($status->project_id !== null && (int) $status->project_id !== (int) $task->project_id)));
            $status = $ambiguous ? null : $status;
            $assigned = $assignments->get($task->project_id.':'.$task->task_id, collect());
            $direct = $assigned->filter(fn ($link) => $link->user_id !== null && $link->role_id === null && $link->team_id === null);
            $linked = $assigned->filter(fn ($link) => $link->role_id !== null || $link->team_id !== null);
            $showRoles = $canRoles && ($capabilities[(string) $task->project_id]['project.roles'] ?? 'none') !== 'none';
            $showTeams = $canTeams && ($capabilities[(string) $task->project_id]['project.teams'] ?? 'none') !== 'none';
            $visibleLinked = $linked->filter(fn ($link) => ($canUsers || $link->user_id === null) && ($link->role_id === null || ($showRoles && (((int) $link->role_scope === 1 && $link->role_project_id === null) || ((int) $link->role_scope === 2 && $link->role_project_id !== null && (int) $link->role_project_id === (int) $task->project_id)))) && ($showTeams || $link->team_id === null));

            return [
                'id' => $task->project_id.':'.$task->task_id, 'projectId' => (string) $task->project_id,
                'name' => $task->name, 'description' => $task->description ?? '',
                'deadline' => Carbon::parse($task->deadline)->format('Y-m-d'),
                'status' => $status->name ?? '', 'statusId' => $status ? (string) $status->status_id : null,
                'statusAmbiguous' => $ambiguous,
                'assigneeIds' => $canUsers ? $direct->pluck('user_id')->unique()->map(fn ($id) => (string) $id)->values()->all() : [],
                'assignee' => $direct->concat($visibleLinked)->pluck('user_id')->filter(fn ($id) => $id !== null)->unique()
                    ->map(fn ($id) => $users->has($id) ? $this->displayName($users->get($id)) : '')->filter()->implode(', '),
                'teamIds' => $showTeams ? $assigned->filter(fn ($link) => $link->team_id !== null && $link->user_id === null && $link->role_id === null)->pluck('team_id')->unique()->map(fn ($id) => (string) $id)->values()->all() : [],
                'linkedAssignments' => $visibleLinked->map(fn ($link) => [
                    'id' => (string) $link->task_link_num,
                    'userId' => $link->user_id === null ? null : (string) $link->user_id,
                    'roleId' => $link->role_id === null ? null : (string) $link->role_id, 'role' => $link->role_name,
                    'teamId' => $link->team_id === null ? null : (string) $link->team_id, 'team' => $link->team_name,
                ])->values()->all(),
            ];
        })->all();
    }

    public function saveStatus(string $project, string $task, mixed $statusId, int $actor, bool $preserveAmbiguous = false): void
    {
        $links = DB::table('link_tasks_statuses')->where('task_id', $task)->get();
        $current = $links->count() === 1 ? DB::table('statuses')->where('status_id', $links->first()->status_id)->first() : null;
        $ambiguous = DB::table('tasks')->where('task_id', $task)->count() !== 1 || $links->count() > 1
            || ($links->isNotEmpty() && (! $current || ($current->project_id !== null && (int) $current->project_id !== (int) $project)));
        if ($ambiguous) {
            if ($preserveAmbiguous && $statusId === null) {
                return;
            }
            abort(409, 'Native status links are ambiguous. An administrator must resolve the task IDs or status links.');
        }
        if ($statusId !== null) {
            $status = DB::table('statuses')->where('status_id', $statusId)->first();
            if (! $status || ($status->project_id !== null && (int) $status->project_id !== (int) $project)) {
                throw ValidationException::withMessages(['statusId' => 'Choose an existing global or matching-project status.']);
            }
        }
        if (($current === null && $statusId === null) || ($current !== null && $statusId !== null && (int) $current->status_id === (int) $statusId)) {
            return;
        }
        DB::table('link_tasks_statuses')->where('task_id', $task)->delete();
        if ($statusId !== null) {
            DB::table('link_tasks_statuses')->insert(['task_id' => (int) $task, 'status_id' => (int) $statusId, ...$this->stamps($actor)]);
        }
    }

    public function saveAssignees(string $project, string $task, array $ids, int $actor): void
    {
        $direct = DB::table('link_tasks_users_roles_teams')->where('project_id', $project)->where('task_id', $task)
            ->whereNull('role_id')->whereNull('team_id')->whereNotNull('user_id');
        $existing = (clone $direct)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        (clone $direct)->whereNotIn('user_id', $ids)->delete();
        foreach (array_diff(array_map('intval', $ids), $existing) as $id) {
            if (! DB::table('users')->where('user_id', $id)->exists()) {
                throw ValidationException::withMessages(['assigneeIds' => 'An assigned user no longer exists.']);
            }
            DB::table('link_tasks_users_roles_teams')->insert([
                'task_link_num' => $this->nextId('link_tasks_users_roles_teams'),
                'project_id' => (int) $project, 'task_id' => (int) $task, 'user_id' => $id,
                'role_id' => null, 'team_id' => null, ...$this->stamps($actor),
            ]);
        }
    }

    private function stamps(int $actor): array
    {
        return ['created_by_id' => $actor, 'modified_by_id' => $actor, 'created_on' => now(), 'modified_on' => now()];
    }

    public function saveTeams(string $project, string $task, array $ids, int $actor): void
    {
        $direct = DB::table('link_tasks_users_roles_teams')->where('project_id', $project)->where('task_id', $task)
            ->whereNull('role_id')->whereNull('user_id')->whereNotNull('team_id');
        $existing = (clone $direct)->pluck('team_id')->map(fn ($id) => (int) $id)->all();
        (clone $direct)->whereNotIn('team_id', $ids)->delete();
        foreach (array_diff(array_map('intval', $ids), $existing) as $id) {
            if (! DB::table('teams')->where('team_id', $id)->exists()) {
                throw ValidationException::withMessages(['teamIds' => 'An assigned team no longer exists.']);
            }
            DB::table('link_tasks_users_roles_teams')->insert([
                'task_link_num' => $this->nextId('link_tasks_users_roles_teams'),
                'project_id' => (int) $project, 'task_id' => (int) $task, 'user_id' => null,
                'role_id' => null, 'team_id' => $id, ...$this->stamps($actor),
            ]);
        }
    }

    public function activityRows(): array
    {
        $links = DB::table('link_audit_log_all as link')
            ->leftJoin('projects as project', 'link.project_id', '=', 'project.project_id')
            ->leftJoin('tasks as task', function ($join): void {
                $join->on('link.task_id', '=', 'task.task_id')->on('link.project_id', '=', 'task.project_id');
            })
            ->leftJoin('users as person', 'link.user_id', '=', 'person.user_id')
            ->leftJoin('statuses as status', 'link.status_id', '=', 'status.status_id')
            ->leftJoin('roles as role', 'link.role_id', '=', 'role.role_id')
            ->leftJoin('teams as team', 'link.team_id', '=', 'team.team_id')
            ->leftJoin('enum_audit_reference_types as type', 'link.reference_type', '=', 'type.enum_id')
            ->select('link.*', 'project.name as project_name', 'task.name as task_name', 'person.first_name', 'person.last_name',
                'status.name as status_name', 'role.name as role_name', 'team.name as team_name', 'type.name as type_name')
            ->orderBy('link.audit_link_num')->get()->groupBy(fn ($link) => $link->time_logged.'|'.$link->creator_user_id);

        return DB::table('audit_log as audit')->join('users as actor', 'audit.user_id', '=', 'actor.user_id')
            ->leftJoin('enum_audit_reasons as reason', 'audit.audit_reason', '=', 'reason.enum_id')
            ->select('audit.*', 'actor.first_name', 'actor.last_name', 'reason.name as reason_name')
            ->orderByDesc('audit.time_logged')->orderByDesc('audit.user_id')->get()->map(function ($event) use ($links): array {
                $references = $links->get($event->time_logged.'|'.$event->user_id, collect());
                $details = $references->flatMap(fn ($link) => array_filter([
                    $link->project_name, $link->task_name,
                    $link->user_id === null ? null : $this->displayName($link),
                    $link->status_name, $link->role_name, $link->team_name,
                    $link->comment_id === null ? null : 'Comment '.$link->comment_id,
                    $link->permission_num === null ? null : 'Permission '.$link->permission_num,
                ]))->unique()->implode(' / ');

                return [
                    'id' => $event->time_logged.'|'.$event->user_id,
                    'at' => Carbon::parse($event->time_logged, config('app.timezone', 'UTC'))->toIso8601String(),
                    'user' => $this->displayName($event),
                    'project' => $references->pluck('project_name')->filter()->unique()->implode(', '),
                    'action' => $event->reason_name ?? (string) $event->audit_reason,
                    'details' => $details,
                    'references' => $references->map(function ($link): array {
                        $reference = ['type' => $link->type_name, 'referenceTypeId' => (string) $link->reference_type];
                        foreach (['user_id', 'project_id', 'task_id', 'comment_id', 'status_id', 'team_id', 'role_id', 'permission_num'] as $column) {
                            $reference[$column] = $link->$column === null ? null : (string) $link->$column;
                        }

                        return $reference;
                    })->all(),
                ];
            })->all();
    }

    public function displayName(object $user): string
    {
        return trim($user->first_name.' '.$user->last_name);
    }

    public function roleRows(int $actor, WorkspaceAccess $access): array
    {
        return DB::table('roles')->orderBy('role_id')->get()->filter(fn ($role) =>
            ((int) $role->scope === 1 && $role->project_id === null)
            || ((int) $role->scope === 2 && $role->project_id !== null
                && $access->allows($actor, 'project.projects', 'read', (int) $role->project_id)
                && $access->allows($actor, 'project.roles', 'read', (int) $role->project_id))
        )->map(function ($role): array {
            $permissions = DB::table('role_permissions as permission')->join('enum_list_permissions as catalog', 'catalog.enum_id', '=', 'permission.name')->join('enum_permission_flags as flag', 'flag.enum_id', '=', 'permission.flag')->where('permission.role_id', $role->role_id)->select('catalog.name as code', 'flag.name as level')->get();
            return ['id' => (string) $role->role_id, 'name' => $role->name, 'scope' => (int) $role->scope === 1 && $role->project_id === null ? 'global' : ((int) $role->scope === 2 && $role->project_id !== null ? 'project' : 'invalid'), 'projectId' => $role->project_id === null ? null : (string) $role->project_id, 'permissions' => (object) $permissions->pluck('level', 'code')->all()];
        })->values()->all();
    }

    public function teamRows(array $visibleRoles): array
    {
        return DB::table('teams')->orderBy('team_id')->get()->map(fn ($team) => ['id' => (string) $team->team_id, 'name' => $team->name, 'description' => $team->description, 'managerId' => (string) $team->manager_id, 'memberIds' => DB::table('link_teams_users')->where('team_id', $team->team_id)->pluck('user_id')->map(fn ($id) => (string) $id)->all(), 'roleIds' => DB::table('link_teams_roles')->where('team_id', $team->team_id)->whereIn('role_id', $visibleRoles)->pluck('role_id')->map(fn ($id) => (string) $id)->all()])->all();
    }
}