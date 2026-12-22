<?php

use App\Models\Project;
use App\Models\ProjectDocument;
use App\Models\Task;
use App\Models\TeamInvitation;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function () {
    TeamInvitation::query()
        ->whereNotNull('expires_at')
        ->where('expires_at', '<', now())
        ->delete();
})->daily()->description('Delete expired team invitations');

// Each morning, email everyone their open tasks that are due today or overdue.
Schedule::command('tasks:send-due-reminders')
    ->dailyAt('08:00')
    ->onOneServer()
    ->description('Email everyone their tasks that are due today or overdue');

Schedule::command('documents:send-renewal-reminders')->dailyAt('08:00')->onOneServer();

// Empty the trash: projects, documents and tasks deleted more than 30 days ago go for good.
Schedule::command('model:prune', ['--model' => [ProjectDocument::class, Project::class, Task::class]])
    ->daily()
    ->description('Permanently delete projects, documents and tasks that have been in the trash for 30 days');
