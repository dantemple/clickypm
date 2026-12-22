<?php

namespace App\Http\Controllers;

use App\Enums\TaskPriority;
use App\Models\Project;
use App\Models\Subtask;
use App\Models\Task;
use App\Models\Team;
use App\Support\ProjectTaskProps;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class MyWorkController extends Controller
{
    public function __invoke(Request $request, Team $current_team, ProjectTaskProps $props): Response
    {
        $user = $request->user();
        abort_if($user->isClientOf($current_team), 403);

        return Inertia::render('my-work', [
            'work' => function () use ($current_team, $user, $request) {
                $projects = $current_team->projects()->active()->with('statuses')->get(['id']);
                $ids = $projects->modelKeys();
                $completed = $request->boolean('completed');
                $tasks = Task::query()->whereIn('project_id', $ids)
                    ->where('assignee_id', $user->id)->where('needs_triage', false);
                $subtasks = Subtask::query()->where('assignee_id', $user->id)
                    ->whereHas('task', fn ($query) => $query->whereIn('project_id', $ids)->where('needs_triage', false)
                        ->when(! $completed, fn ($query) => $query->whereNull('completed_at')))
                    ->with('task:id,project_id,number,title,status_id,priority');
                foreach ([$tasks, $subtasks] as $query) {
                    if ($completed) {
                        $query->whereNotNull('completed_at')->latest('completed_at')->orderByDesc('id')->limit(100);
                    } else {
                        $query->whereNull('completed_at');
                    }
                }

                $rows = $tasks->get(['id', 'project_id', 'number', 'title', 'status_id', 'priority', 'due_date', 'completed_at'])
                    ->map(fn (Task $task) => $this->row($task))->all();
                foreach ($subtasks->get() as $subtask) {
                    $rows[] = $this->row($subtask->task, $subtask);
                }

                return [
                    'items' => $rows,
                    'completed' => $completed,
                    'statuses' => $projects->mapWithKeys(fn (Project $project) => [$project->id => $project->statuses->map->only(['id', 'name', 'color', 'is_done'])]),
                    'priorities' => TaskPriority::options(),
                ];
            },
            'panel' => function () use ($request, $current_team, $props) {
                if (! $request->filled('task')) {
                    return null;
                }
                $project = $current_team->projects()->active()
                    ->whereHas('tasks', fn ($q) => $q->whereKey($request->integer('task'))->where('needs_triage', false))->first();

                return $project ? $props->forProject($request, $current_team, $project, panelOnly: true) : null;
            },
        ]);
    }

    /** @return array<string, mixed> */
    private function row(Task $task, ?Subtask $subtask = null): array
    {
        $item = $subtask ?? $task;

        return [
            ...$task->only(['id', 'project_id', 'number', 'status_id']),
            'priority' => $task->priority?->value,
            'subtask_id' => $subtask?->id,
            'parent' => $subtask ? $task->title : null,
            'title' => $item->title,
            'due_date' => $item->due_date?->toDateString(),
            'completed_at' => $item->completed_at?->toIso8601String(),
        ];
    }
}
