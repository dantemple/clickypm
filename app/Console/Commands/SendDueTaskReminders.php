<?php

namespace App\Console\Commands;

use App\Models\Subtask;
use App\Models\Task;
use App\Notifications\Tasks\DueTasksReminder;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;

class SendDueTaskReminders extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'tasks:send-due-reminders';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Email everyone a list of their open tasks that are due today or overdue';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $tasks = Task::query()
            ->whereNotNull('assignee_id')
            ->whereNull('completed_at')
            ->where('needs_triage', false)
            ->whereDate('due_date', '<=', today())
            // Leave out tasks whose project is archived or in the trash, or whose workspace is gone.
            ->whereHas('project', fn ($query) => $query->active()->whereHas('team'))
            ->with(['project.team', 'assignee'])
            ->orderBy('due_date')
            ->orderBy('id')
            ->get();

        $subtasks = Subtask::openAssignments()->whereDate('due_date', '<=', today())
            ->with(['task.project.team', 'assignee'])->orderBy('due_date')->orderBy('id')->get();
        $byUser = $tasks->groupBy('assignee_id');
        $checklists = $subtasks->groupBy('assignee_id');
        $sent = 0;

        foreach ($byUser->keys()->concat($checklists->keys())->unique() as $id) {
            $assigned = $byUser->get($id, new Collection);
            $items = $checklists->get($id, new Collection);
            $user = $assigned->first()->assignee ?? $items->first()?->assignee;
            if (! $user?->reminder_emails) {
                continue;
            }

            // Membership may have changed since assignment. Clients cannot tick subtasks.
            $visible = $assigned->filter(fn (Task $task) => $user->can('view', $task->project))->values();
            $open = $items->filter(fn (Subtask $item) => $user->can('update', $item->task->project))->values();
            if ($visible->isEmpty() && $open->isEmpty()) {
                continue;
            }

            $user->notify(new DueTasksReminder($visible, $open));
            $sent++;
        }

        $this->info(trans_choice(':count reminder sent.|:count reminders sent.', $sent));

        return self::SUCCESS;
    }
}
