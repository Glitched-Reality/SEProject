<?php

namespace App\Http\Controllers;

use App\Services\WorkspaceAccess;
use App\Services\WorkspaceStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WorkspaceManagementController
{
    public function __construct(private WorkspaceStore $store, private WorkspaceAccess $access) {}

    public function createUser(Request $request): JsonResponse
    {
        $actor = (int) $request->attributes->get('workspace_user')->user_id;
        $this->access->require($actor, 'system.users', 'write');
        $data = $request->validate([
            'firstName' => ['required', 'string', 'max:100'], 'lastName' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:12', 'max:72'],
            'roleIds' => ['present', 'array'], 'roleIds.*' => ['integer', 'distinct', 'min:0', 'max:2147483647'],
            'isSuperuser' => ['prohibited'], 'is_superuser' => ['prohibited'],
        ]);
        if (strlen($data['password']) > 72) {
            throw ValidationException::withMessages(['password' => 'The password must not exceed 72 bytes.']);
        }
        $hash = Hash::make($data['password']);
        $id = $this->store->transaction(function () use ($actor, $data, $hash): int {
            $this->access->require($actor, 'system.users', 'write');
            $this->requireDelegableRoles($actor, $data['roleIds']);
            $this->requireRepresentableRoles($actor, [], $data['roleIds']);
            $this->ensureIds('roles', 'role_id', $data['roleIds'], 'roleIds');
            if (DB::table('users')->where('email', $data['email'])->exists()) {
                throw ValidationException::withMessages(['email' => 'The email has already been taken.']);
            }
            $id = $this->store->nextId('users');
            DB::table('users')->insert(['user_id' => $id, 'is_superuser' => 0, 'first_name' => $data['firstName'], 'last_name' => $data['lastName'], 'email' => $data['email'], 'password' => $hash, 'last_login' => null, ...$this->stamps($actor)]);
            foreach ($data['roleIds'] as $roleId) {
                DB::table('link_users_roles')->insert(['user_id' => $id, 'role_id' => (int) $roleId, ...$this->stamps($actor)]);
            }
            $this->store->activity($actor, null, 'user.created', null, 'users', $id);
            return $id;
        });
        return response()->json(['id' => (string) $id], 201);
    }

    public function roles(Request $request): JsonResponse
    {
        $actor = (int) $request->attributes->get('workspace_user')->user_id;
        $this->access->require($actor, 'system.roles', 'read');
        return response()->json(['roles' => $this->store->roleRows($actor, $this->access)])->header('Cache-Control', 'no-store, private');
    }

    public function createRole(Request $request): JsonResponse
    {
        $actor = (int) $request->attributes->get('workspace_user')->user_id;
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'scope' => ['required', Rule::in(['global', 'system', 'all-projects', 'project'])],
            'projectId' => ['present', 'nullable', 'integer', 'min:0', 'max:2147483647'],
            'permissions' => ['present', 'array'], 'permissions.*' => ['required', Rule::in(['none', 'read', 'write'])],
        ]);
        $projectRole = $data['scope'] === 'project';
        if ($projectRole !== ($data['projectId'] !== null)) {
            throw ValidationException::withMessages(['projectId' => 'Project roles require a project ID; global roles must not have one.']);
        }
        foreach ($data['permissions'] as $code => $flag) {
            if (! is_string($code) || ! in_array($code, WorkspaceAccess::CODES, true)
                || ($projectRole && ! str_starts_with($code, 'project.'))
                || ($data['scope'] === 'system' && ! str_starts_with($code, 'system.'))
                || ($data['scope'] === 'all-projects' && ! str_starts_with($code, 'project.'))) {
                throw ValidationException::withMessages(['permissions' => 'Permission code is invalid for this scope.']);
            }
        }
        $id = $this->store->transaction(function () use ($actor, $data, $projectRole): int {
            $this->requireRoleScope($actor, $projectRole ? (int) $data['projectId'] : null);
            if ($projectRole && ! DB::table('projects')->where('project_id', $data['projectId'])->exists()) {
                throw ValidationException::withMessages(['projectId' => 'Project does not exist.']);
            }
            $this->requireDelegablePermissions($actor, $data['permissions'], $projectRole ? (int) $data['projectId'] : null);
            foreach (array_keys($data['permissions']) as $code) {
                abort_unless($this->access->validCatalog($code), 409, 'Permission catalog is missing or ambiguous.');
            }
            $id = $this->store->nextId('roles');
            DB::table('roles')->insert(['role_id' => $id, 'name' => $data['name'], 'scope' => $projectRole ? 2 : 1, 'project_id' => $projectRole ? (int) $data['projectId'] : null, ...$this->stamps($actor)]);
            foreach ($data['permissions'] as $code => $flag) {
                DB::table('role_permissions')->insert(['permission_num' => $this->store->nextId('role_permissions'), 'role_id' => $id, 'name' => DB::table('enum_list_permissions')->where('name', $code)->value('enum_id'), 'flag' => DB::table('enum_permission_flags')->where('name', $flag)->value('enum_id'), ...$this->stamps($actor)]);
            }
            $this->store->activity($actor, $projectRole ? (int) $data['projectId'] : null, 'role.created', null, 'roles', $id);
            return $id;
        });
        return response()->json(['id' => (string) $id], 201);
    }

    public function createTeam(Request $request): JsonResponse
    {
        $actor = (int) $request->attributes->get('workspace_user')->user_id;
        $this->requireTeamWrite($actor);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:255'],
            'managerId' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'memberIds' => ['present', 'array'], 'memberIds.*' => ['integer', 'distinct', 'min:0', 'max:2147483647'],
            'roleIds' => ['present', 'array'], 'roleIds.*' => ['integer', 'distinct', 'min:0', 'max:2147483647'],
        ]);
        $id = $this->store->transaction(function () use ($actor, $data): int {
            $this->requireTeamWrite($actor);
            if ($data['roleIds'] !== []) {
                $this->access->requireSuperuser($actor);
            }
            $this->ensureIds('users', 'user_id', [$data['managerId']], 'managerId');
            $this->ensureIds('users', 'user_id', $data['memberIds'], 'memberIds');
            $this->requireRepresentableRoles($actor, [], $data['roleIds']);
            $this->ensureIds('roles', 'role_id', $data['roleIds'], 'roleIds');
            $id = $this->store->nextId('teams');
            DB::table('teams')->insert(['team_id' => $id, 'manager_id' => (int) $data['managerId'], 'name' => $data['name'], 'description' => $data['description'] ?? null, ...$this->stamps($actor)]);
            foreach ($data['memberIds'] as $memberId) {
                DB::table('link_teams_users')->insert(['team_id' => $id, 'user_id' => (int) $memberId, ...$this->stamps($actor)]);
            }
            foreach ($data['roleIds'] as $roleId) {
                DB::table('link_teams_roles')->insert(['team_id' => $id, 'role_id' => (int) $roleId, ...$this->stamps($actor)]);
            }
            $this->store->activity($actor, null, 'team.created', null, 'teams', $id);
            return $id;
        });
        return response()->json(['id' => (string) $id], 201);
    }

    public function updateRole(Request $request, string $role): JsonResponse
    {
        $actor = (int) $request->attributes->get('workspace_user')->user_id;
        $this->requireAnyRoleWrite($actor);
        $data = $request->validate(['name' => ['required', 'string', 'max:255'], 'permissions' => ['present', 'array'], 'permissions.*' => ['required', Rule::in(['none', 'read', 'write'])]]);
        $this->store->transaction(function () use ($actor, $role, $data): void {
            $this->requireAnyRoleWrite($actor);
            $record = DB::table('roles')->where('role_id', $role)->lockForUpdate()->first();
            abort_unless($record, 404);
            $global = (int) $record->scope === 1 && $record->project_id === null;
            $project = (int) $record->scope === 2 && $record->project_id !== null;
            $superuser = (int) DB::table('users')->where('user_id', $actor)->value('is_superuser') === 1;
            if (! $global && ! $project) {
                abort($superuser ? 409 : 404, $superuser ? 'Role scope is invalid.' : 'Not found.');
            }
            abort_unless($global ? $this->access->allows($actor, 'system.roles', 'write') :
                ($this->access->allows($actor, 'project.projects', 'read', (int) $record->project_id)
                    && $this->access->allows($actor, 'project.roles', 'write', (int) $record->project_id)), 404);
            $existing = DB::table('role_permissions as permission')
                ->leftJoin('enum_list_permissions as catalog', 'catalog.enum_id', '=', 'permission.name')
                ->leftJoin('enum_permission_flags as flag', 'flag.enum_id', '=', 'permission.flag')
                ->where('permission.role_id', $role)->select('permission.permission_num', 'catalog.name as code', 'flag.name as level')->get();
            $seen = [];
            foreach ($existing as $permission) {
                $code = $permission->code;
                abort_unless(is_string($code) && in_array($code, WorkspaceAccess::CODES, true)
                    && ! isset($seen[$code]) && in_array($permission->level, ['none', 'read', 'write'], true)
                    && (! $project || str_starts_with($code, 'project.')) && $this->access->validCatalog($code), 409, 'Existing role permissions are unsupported or ambiguous.');
                $seen[$code] = true;
            }
            $this->requireDelegableRoles($actor, [(int) $role]);
            $this->requireDelegablePermissions($actor, $data['permissions'], $project ? (int) $record->project_id : null);
            foreach ($data['permissions'] as $code => $flag) {
                if (! is_string($code) || ! in_array($code, WorkspaceAccess::CODES, true) || ($project && ! str_starts_with($code, 'project.'))) {
                    throw ValidationException::withMessages(['permissions' => 'Permission code is invalid for this scope.']);
                }
                abort_unless($this->access->validCatalog($code), 409, 'Permission catalog is missing or ambiguous.');
            }
            DB::table('roles')->where('role_id', $role)->update(['name' => $data['name'], 'modified_by_id' => $actor, 'modified_on' => now()]);
            $existing = $existing->groupBy('code');
            foreach ($existing as $code => $rows) {
                if (! in_array($code, WorkspaceAccess::CODES, true)) {
                    continue;
                }
                abort_unless($rows->count() === 1 && $this->access->validCatalog($code), 409, 'Existing permission catalog is ambiguous.');
                $flag = $data['permissions'][$code] ?? 'none';
                if ($rows->first()->level !== $flag) {
                    DB::table('role_permissions')->where('role_id', $role)->where('permission_num', $rows->first()->permission_num)->update(['flag' => DB::table('enum_permission_flags')->where('name', $flag)->value('enum_id'), 'modified_by_id' => $actor, 'modified_on' => now()]);
                }
            }
            foreach ($data['permissions'] as $code => $flag) {
                if (! $existing->has($code)) {
                    DB::table('role_permissions')->insert(['permission_num' => $this->store->nextId('role_permissions'), 'role_id' => (int) $role, 'name' => DB::table('enum_list_permissions')->where('name', $code)->value('enum_id'), 'flag' => DB::table('enum_permission_flags')->where('name', $flag)->value('enum_id'), ...$this->stamps($actor)]);
                }
            }
            $this->store->activity($actor, $project ? (int) $record->project_id : null, 'role.updated', null, 'roles', (int) $role);
        });
        return response()->json(['ok' => true]);
    }

    public function updateUserRoles(Request $request, string $user): JsonResponse
    {
        $actor = (int) $request->attributes->get('workspace_user')->user_id;
        $this->access->require($actor, 'system.users', 'write');
        $data = $request->validate(['roleIds' => ['present', 'array'], 'roleIds.*' => ['integer', 'distinct', 'min:0', 'max:2147483647']]);
        $this->store->transaction(function () use ($actor, $user, $data): void {
            $this->access->require($actor, 'system.users', 'write');
            $target = DB::table('users')->where('user_id', $user)->lockForUpdate()->first();
            abort_unless($target, 404);
            if ((int) $target->is_superuser === 1) {
                $this->access->requireSuperuser($actor);
            }
            $existing = DB::table('link_users_roles')->where('user_id', $user)->pluck('role_id')->all();
            $this->requireRepresentableRoles($actor, $existing, $data['roleIds']);
            $this->requireDelegableRoles($actor, array_unique([...$existing, ...$data['roleIds']]));
            $this->ensureIds('roles', 'role_id', $data['roleIds'], 'roleIds');
            $this->syncLinks('link_users_roles', 'user_id', (int) $user, 'role_id', $existing, $data['roleIds'], $actor);
            $this->store->activity($actor, null, 'user.roles.updated', null, 'users', (int) $user);
        });
        return response()->json(['ok' => true]);
    }

    public function updateTeam(Request $request, string $team): JsonResponse
    {
        $actor = (int) $request->attributes->get('workspace_user')->user_id;
        $this->requireTeamWrite($actor);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:255'],
            'managerId' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'memberIds' => ['present', 'array'], 'memberIds.*' => ['integer', 'distinct', 'min:0', 'max:2147483647'],
            'roleIds' => ['present', 'array'], 'roleIds.*' => ['integer', 'distinct', 'min:0', 'max:2147483647'],
        ]);
        $this->store->transaction(function () use ($actor, $team, $data): void {
            $this->requireTeamWrite($actor);
            abort_unless(DB::table('teams')->where('team_id', $team)->lockForUpdate()->first(), 404);
            if ($data['roleIds'] !== [] || DB::table('link_teams_roles')->where('team_id', $team)->exists()) {
                $this->access->requireSuperuser($actor);
            }
            $this->ensureIds('users', 'user_id', [$data['managerId']], 'managerId');
            $this->ensureIds('users', 'user_id', $data['memberIds'], 'memberIds');
            $existingRoles = DB::table('link_teams_roles')->where('team_id', $team)->pluck('role_id')->all();
            $existingMembers = DB::table('link_teams_users')->where('team_id', $team)->pluck('user_id')->all();
            $this->requireRepresentableRoles($actor, $existingRoles, $data['roleIds']);
            $this->ensureIds('roles', 'role_id', $data['roleIds'], 'roleIds');
            DB::table('teams')->where('team_id', $team)->update(['name' => $data['name'], 'description' => $data['description'] ?? null, 'manager_id' => (int) $data['managerId'], 'modified_by_id' => $actor, 'modified_on' => now()]);
            $this->syncLinks('link_teams_users', 'team_id', (int) $team, 'user_id', $existingMembers, $data['memberIds'], $actor);
            $this->syncLinks('link_teams_roles', 'team_id', (int) $team, 'role_id', $existingRoles, $data['roleIds'], $actor);
            $this->store->activity($actor, null, 'team.updated', null, 'teams', (int) $team);
        });
        return response()->json(['ok' => true]);
    }

    private function requireTeamWrite(int $actor): void
    {
        $this->access->require($actor, 'system.teams', 'write');
        $this->access->require($actor, 'system.users', 'read');
        $this->access->require($actor, 'system.roles', 'read');
    }

    private function requireAnyRoleWrite(int $actor): void
    {
        if ($this->access->allows($actor, 'system.roles', 'write')) {
            return;
        }
        foreach (DB::table('projects')->pluck('project_id') as $projectId) {
            if ($this->access->allows($actor, 'project.projects', 'read', (int) $projectId)
                && $this->access->allows($actor, 'project.roles', 'write', (int) $projectId)) {
                return;
            }
        }
        abort(403, 'Permission denied.');
    }

    private function requireRepresentableRoles(int $actor, array $existing, array $requested): void
    {
        if ($existing === [] && $requested === []) {
            return;
        }
        $this->access->require($actor, 'system.roles', 'read');
        $visible = array_column($this->store->roleRows($actor, $this->access), 'id');
        $existing = array_map('strval', $existing);
        $requested = array_map('strval', $requested);
        abort_if(array_diff($existing, $visible), 409, 'Existing roles cannot be represented safely.');
        $missing = array_diff($requested, $visible);
        if ($missing !== []) {
            abort_if(DB::table('roles')->whereIn('role_id', $missing)->count() !== count($missing), 404);
            abort(409, 'Requested roles cannot be represented safely.');
        }
    }

    private function syncLinks(string $table, string $ownerColumn, int $owner, string $valueColumn, array $existing, array $requested, int $actor): void
    {
        $existing = array_map('intval', $existing);
        $requested = array_map('intval', $requested);
        $removed = array_diff($existing, $requested);
        if ($removed !== []) {
            DB::table($table)->where($ownerColumn, $owner)->whereIn($valueColumn, $removed)->delete();
        }
        foreach (array_diff($requested, $existing) as $value) {
            DB::table($table)->insert([$ownerColumn => $owner, $valueColumn => $value, ...$this->stamps($actor)]);
        }
    }

    private function requireRoleScope(int $actor, ?int $project): void
    {
        if ($project === null) {
            $this->access->require($actor, 'system.roles', 'write');
            return;
        }
        $this->access->require($actor, 'project.projects', 'read', $project);
        $this->access->require($actor, 'project.roles', 'write', $project);
    }

    private function requireDelegablePermissions(int $actor, array $permissions, ?int $project): void
    {
        if ((int) DB::table('users')->where('user_id', $actor)->value('is_superuser') === 1) {
            return;
        }
        foreach ($permissions as $code => $flag) {
            abort_unless(is_string($code) && in_array($code, WorkspaceAccess::CODES, true)
                && in_array($flag, ['none', 'read', 'write'], true)
                && ($project === null || str_starts_with($code, 'project.'))
                && $this->access->validCatalog($code), 403, 'Role contains an invalid or undelegable permission.');
            $level = $project === null ? $this->access->globalLevel($actor, $code) : $this->access->level($actor, $code, $project);
            abort_unless($flag === 'none' || $level === 'write' || ($flag === 'read' && $level === 'read'), 403, 'Cannot delegate a permission above your own access.');
        }
    }

    private function requireDelegableRoles(int $actor, array $ids): void
    {
        if ((int) DB::table('users')->where('user_id', $actor)->value('is_superuser') === 1) {
            return;
        }
        foreach (array_unique($ids) as $id) {
            $role = DB::table('roles')->where('role_id', $id)->first();
            abort_unless($role, 403, 'Role cannot be delegated.');
            $global = (int) $role->scope === 1 && $role->project_id === null;
            $project = (int) $role->scope === 2 && $role->project_id !== null;
            abort_unless($global || $project, 403, 'Role scope is invalid.');
            $projectId = $project ? (int) $role->project_id : null;
            $this->requireRoleScope($actor, $projectId);
            $permissions = DB::table('role_permissions as permission')
                ->leftJoin('enum_list_permissions as catalog', 'catalog.enum_id', '=', 'permission.name')
                ->leftJoin('enum_permission_flags as flag', 'flag.enum_id', '=', 'permission.flag')
                ->where('permission.role_id', $id)->select('catalog.name as code', 'flag.name as level')->get();
            $seen = [];
            foreach ($permissions as $permission) {
                abort_unless(is_string($permission->code) && ! isset($seen[$permission->code]), 403, 'Role permissions are ambiguous.');
                $seen[$permission->code] = true;
                $this->requireDelegablePermissions($actor, [$permission->code => $permission->level], $projectId);
            }
        }
    }

    private function ensureIds(string $table, string $column, array $ids, string $field): void
    {
        if (DB::table($table)->whereIn($column, $ids)->count() !== count($ids)) {
            throw ValidationException::withMessages([$field => 'One or more IDs do not exist.']);
        }
    }

    private function stamps(int $actor): array
    {
        return ['created_by_id' => $actor, 'modified_by_id' => $actor, 'created_on' => now(), 'modified_on' => now()];
    }
}