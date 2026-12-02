<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class WorkspaceAccess
{
    public const CODES = [
        'system.users', 'system.roles', 'system.teams', 'system.projects', 'system.audit',
        'project.projects', 'project.tasks', 'project.teams', 'project.roles',
    ];

    public function level(int $actor, string $code, ?int $project = null): string
    {
        if (! in_array($code, self::CODES, true) || (str_starts_with($code, 'project.') && $project === null)) {
            return 'none';
        }
        return $this->resolveLevel($actor, $code, $project);
    }

    public function globalLevel(int $actor, string $code): string
    {
        if (! in_array($code, self::CODES, true)) {
            return 'none';
        }
        return $this->resolveLevel($actor, $code, null);
    }

    private function resolveLevel(int $actor, string $code, ?int $project): string
    {
        $user = DB::table('users')->where('user_id', $actor)->first();
        if (! $user) {
            return 'none';
        }
        if ((int) $user->is_superuser === 1) {
            return 'write';
        }
        if (! $this->validCatalog($code)) {
            return 'none';
        }
        $direct = DB::table('link_users_roles')->where('user_id', $actor)->pluck('role_id');
        $teams = DB::table('link_teams_users')->where('user_id', $actor)->pluck('team_id');
        $roleIds = $direct->merge(DB::table('link_teams_roles')->whereIn('team_id', $teams)->pluck('role_id'))->unique();
        $rows = DB::table('role_permissions as permission')
            ->join('roles as role', 'role.role_id', '=', 'permission.role_id')
            ->join('enum_list_permissions as catalog', 'catalog.enum_id', '=', 'permission.name')
            ->leftJoin('enum_permission_flags as flag', 'flag.enum_id', '=', 'permission.flag')
            ->whereIn('role.role_id', $roleIds)->where('catalog.name', $code)
            ->select('role.role_id', 'role.scope', 'role.project_id', 'catalog.name as code', 'flag.name as flag')->get()
            ->filter(fn ($row) => $row->code === $code)->groupBy('role_id');
        $best = 0;
        foreach ($rows as $roleRows) {
            if ($roleRows->count() !== 1) {
                continue;
            }
            $row = $roleRows->first();
            $global = (int) $row->scope === 1 && $row->project_id === null;
            $specific = (int) $row->scope === 2 && $row->project_id !== null && (int) $row->project_id === $project;
            if (! $global && (! str_starts_with($code, 'project.') || ! $specific)) {
                continue;
            }
            $best = max($best, match ($row->flag) { 'read' => 1, 'write' => 2, default => 0 });
        }

        return ['none', 'read', 'write'][$best];
    }

    public function validCatalog(string $code): bool
    {
        if (! in_array($code, self::CODES, true)) {
            return false;
        }
        foreach (['global' => 1, 'project' => 2] as $name => $id) {
            $scope = DB::table('enum_scopes')->get()->filter(fn ($row) => strtolower($row->name) === $name);
            if ($scope->count() !== 1 || $scope->first()->name !== $name || (int) $scope->first()->enum_id !== $id) {
                return false;
            }
        }
        foreach (['none', 'read', 'write'] as $name) {
            $flags = DB::table('enum_permission_flags')->get()->filter(fn ($row) => strtolower($row->name) === $name);
            if ($flags->count() !== 1 || $flags->first()->name !== $name) {
                return false;
            }
        }
        $rows = DB::table('enum_list_permissions')->get()->filter(fn ($row) => strtolower($row->name) === $code);
        $expected = str_starts_with($code, 'system.') ? 1 : 2;

        return $rows->count() === 1 && $rows->first()->name === $code && (int) $rows->first()->scope === $expected;
    }

    public function allows(int $actor, string $code, string $needed, ?int $project = null): bool
    {
        $level = $this->level($actor, $code, $project);

        return $needed === 'read' ? $level !== 'none' : $level === 'write';
    }

    public function require(int $actor, string $code, string $needed, ?int $project = null): void
    {
        abort_unless($this->allows($actor, $code, $needed, $project), 403, 'Permission denied.');
    }

    public function requireSuperuser(int $actor): void
    {
        abort_unless((int) DB::table('users')->where('user_id', $actor)->value('is_superuser') === 1, 403, 'Superuser access required.');
    }
}