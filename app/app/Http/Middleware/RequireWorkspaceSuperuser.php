<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class RequireWorkspaceSuperuser
{
    public function handle(Request $request, Closure $next): Response
    {
        $userId = $request->session()->get('workspace_user_id');
        abort_unless($userId !== null, 401, 'Authentication required.');
        $user = DB::table('users')->where('user_id', $userId)->first();
        abort_unless($user, 401, 'Your session is no longer valid.');
        abort_unless((int) $user->is_superuser === 1, 403, 'Superuser access required.');
        $request->attributes->set('workspace_user', $user);

        return $next($request);
    }
}