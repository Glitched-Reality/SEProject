<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\WorkspaceController;
use App\Http\Controllers\WorkspaceManagementController;
use App\Http\Middleware\RequireWorkspaceSuperuser;

Route::get('/', function () {
    return view('workspace');
});

Route::get('/login', function () {
    return redirect('/#/login');
});

Route::get('/home', function () {
    return redirect('/#/dashboard');
});

Route::prefix('api')->group(function (): void {
    Route::get('/workspace', [WorkspaceController::class, 'workspace']);
    Route::post('/setup', [WorkspaceController::class, 'setup'])->middleware('throttle:3,1,workspace-setup:');
    Route::post('/login', [WorkspaceController::class, 'login'])->middleware('throttle:5,1,workspace-login:');

    Route::middleware(RequireWorkspaceSuperuser::class)->group(function (): void {
        Route::post('/logout', [WorkspaceController::class, 'logout']);
        Route::post('/users', [WorkspaceManagementController::class, 'createUser']);
        Route::get('/roles', [WorkspaceManagementController::class, 'roles']);
        Route::post('/roles', [WorkspaceManagementController::class, 'createRole']);
        Route::put('/roles/{role}', [WorkspaceManagementController::class, 'updateRole'])->whereNumber('role');
        Route::put('/users/{user}/roles', [WorkspaceManagementController::class, 'updateUserRoles'])->whereNumber('user');
        Route::post('/teams', [WorkspaceManagementController::class, 'createTeam']);
        Route::put('/teams/{team}', [WorkspaceManagementController::class, 'updateTeam'])->whereNumber('team');
        Route::post('/projects', [WorkspaceController::class, 'createProject']);
        Route::post('/projects/{project}/tasks', [WorkspaceController::class, 'createTask'])->whereNumber('project');
        Route::put('/projects/{project}/tasks/{task}', [WorkspaceController::class, 'updateTask'])->whereNumber(['project', 'task']);
        Route::patch('/projects/{project}/tasks/{task}/status', [WorkspaceController::class, 'updateStatus'])->whereNumber(['project', 'task']);
    });
});