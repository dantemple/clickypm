<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Models\Project;
use App\Models\Task;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Every project with how much of it is done, overdue or waiting.
 */
class ListProjects extends Tool
{
    public function name(): string
    {
        return 'list_projects';
    }

    public function description(): string
    {
        return 'List every project in the workspace with its description, its statuses and how many tasks are open, done, overdue and unassigned. '
            .'Use it for an overview of how projects are going, before drilling into one with find_tasks.';
    }

    public function properties(): array
    {
        return [];
    }

    public function rules(): array
    {
        return [];
    }

    protected function handle(User $user, Team $team, array $input): array
    {
        $isClient = $user->isClientOf($team);
        $today = today()->toDateString();

        // Requests still awaiting triage aren't tasks yet, so they're counted apart.
        $tasks = function (Builder $query) use ($user, $isClient): Builder {
            /** @var Builder<Task> $query */
            return $query->visibleTo($user, $isClient)->where('needs_triage', false);
        };
        $open = fn (Builder $query): Builder => $tasks($query)->whereNull('completed_at');

        $projects = $this->projects($user, $team)
            ->with('statuses:id,project_id,name,is_done')
            ->withCount([
                'tasks as open_count' => $open,
                'tasks as done_count' => fn (Builder $query) => $tasks($query)->whereNotNull('completed_at'),
                'tasks as overdue_count' => fn (Builder $query) => $open($query)->where('due_date', '<', $today),
                'tasks as unassigned_count' => fn (Builder $query) => $open($query)->whereNull('assignee_id'),
                'tasks as requests_count' => function (Builder $query) use ($user, $isClient) {
                    /** @var Builder<Task> $query */
                    $query->visibleTo($user, $isClient)->where('needs_triage', true);
                },
            ])
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        return [
            'projects' => $projects->map(fn (Project $project) => [
                'key' => $project->key,
                'name' => $project->name,
                'description' => $project->description ? Str::limit($project->description, 300) : null,
                'statuses' => $project->statuses->pluck('name')->all(),
                'open_tasks' => (int) $project->getAttribute('open_count'),
                'done_tasks' => (int) $project->getAttribute('done_count'),
                'overdue_tasks' => (int) $project->getAttribute('overdue_count'),
                'unassigned_open_tasks' => (int) $project->getAttribute('unassigned_count'),
                'requests_awaiting_triage' => (int) $project->getAttribute('requests_count'),
            ])->all(),
        ];
    }
}
