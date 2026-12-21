<?php

namespace App\Actions\Tasks;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class BulkUpdateTasks
{
    public function __construct(protected SendTaskNotifications $notifications) {}

    /**
     * Set the same fields on several of the project's tasks. Each is saved on
     * its own, so its history and completion date stay right, but someone
     * given several tasks hears about them once.
     *
     * @param  array<int, int>  $ids
     * @param  array<string, mixed>  $fields  Validated task columns.
     */
    public function handle(User $user, Project $project, array $ids, array $fields): void
    {
        $assigned = DB::transaction(fn () => $project->tasks()
            ->where('needs_triage', false)
            ->whereKey($ids)
            ->lockForUpdate()
            ->get()
            ->each(fn (Task $task) => $task->update($fields))
            ->filter(fn (Task $task) => $task->wasChanged('assignee_id') && $task->assignee_id)
            ->values());

        $this->notifications->tasksAssigned($assigned, $user);
    }
}
