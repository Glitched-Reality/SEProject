<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class WorkspaceStore
{
    public function lock(): void
    {
        DB::table('workspace_settings')->where('id', 1)->update(['id' => 1]);
        $settings = DB::table('workspace_settings')->where('id', 1)->lockForUpdate()->first();
        if (! $settings) {
            throw new \RuntimeException('Workspace settings singleton is missing. Run the workspace migration before using the API.');
        }
    }

    public function nextId(string $table): int
    {
        $column = match ($table) {
            'users' => 'user_id',
            'projects' => 'project_id',
            'tasks' => 'task_id',
        };
        $sequence = DB::table('workspace_id_sequences')->where('name', $table)->lockForUpdate()->first();
        $maximum = (int) (DB::table($table)->max($column) ?? 0);
        $next = max(0, $maximum, (int) ($sequence->last_id ?? 0)) + 1;
        abort_if($next > 2147483647, 409, 'The core integer ID space is exhausted.');
        DB::table('workspace_id_sequences')->updateOrInsert(['name' => $table], ['last_id' => $next]);

        return $next;
    }

    public function activity(int $userId, ?int $projectId, string $action, string $details): void
    {
        DB::table('workspace_activity')->insert([
            'user_id' => $userId,
            'project_id' => $projectId,
            'action' => $action,
            'details' => $details,
            'created_at' => now(),
        ]);
    }

    public function displayName(object $user): string
    {
        return trim($user->first_name.' '.$user->last_name);
    }
}