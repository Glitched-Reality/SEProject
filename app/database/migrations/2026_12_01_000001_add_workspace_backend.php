<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['users', 'projects', 'tasks'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException('Import private/dbsetupWithLinkTables.sql into the configured database before running migrations. Missing core table: '.$table);
            }
        }

        Schema::create('workspace_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('name')->nullable();
        });
        DB::table('workspace_settings')->insert(['id' => 1, 'name' => null]);

        Schema::create('workspace_id_sequences', function (Blueprint $table): void {
            $table->string('name', 32)->primary();
            $table->integer('last_id');
        });

        Schema::create('workspace_task_details', function (Blueprint $table): void {
            $table->integer('task_id');
            $table->integer('project_id');
            $table->integer('assignee_id')->nullable();
            $table->string('priority', 16)->default('Medium');
            $table->string('status', 32)->default('Not Started');
            $table->primary(['task_id', 'project_id']);
            $table->foreign(['task_id', 'project_id'])->references(['task_id', 'project_id'])->on('tasks');
            $table->foreign('assignee_id')->references('user_id')->on('users');
        });

        Schema::create('workspace_activity', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->integer('project_id')->nullable();
            $table->integer('user_id');
            $table->string('action', 64);
            $table->text('details');
            $table->dateTime('created_at');
            $table->foreign('project_id')->references('project_id')->on('projects');
            $table->foreign('user_id')->references('user_id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_activity');
        Schema::dropIfExists('workspace_task_details');
        Schema::dropIfExists('workspace_id_sequences');
        Schema::dropIfExists('workspace_settings');
    }
};