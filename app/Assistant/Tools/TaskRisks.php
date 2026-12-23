<?php

namespace App\Assistant\Tools;

use App\Assistant\ReportTool;
use App\Enums\TeamFeature;
use App\Models\Task;
use App\Models\TaskDependency;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;

class TaskRisks extends ReportTool
{
    public const LIMIT = 25;

    public function name(): string
    {
        return 'task_risks';
    }

    public function description(): string
    {
        return 'Identify overdue, stalled or blocked open tasks. Call once per risk. Returns an exact count, totals per project and up to 25 examples. Stalled means no recorded activity for at least days (default 14), excluding future starts. Blocked means an unfinished predecessor, only when Gantt is enabled.';
    }

    public function properties(): array
    {
        return parent::properties() + [
            'risk' => ['type' => 'string', 'enum' => ['overdue', 'stalled', 'blocked']],
            'days' => ['type' => 'integer', 'description' => 'Inactivity threshold for stalled tasks, 1–365.'],
            'assignee' => ['type' => 'string', 'description' => 'Optional member name, me or unassigned.'],
        ];
    }

    public function rules(): array
    {
        return parent::rules() + [
            'risk' => ['required', Rule::in(['overdue', 'stalled', 'blocked'])],
            'days' => ['sometimes', 'integer', 'min:1', 'max:365', 'prohibited_unless:risk,stalled'],
            'assignee' => ['sometimes', 'required', 'string', 'max:100'],
        ];
    }

    public function required(): array
    {
        return ['risk'];
    }

    protected function handle(User $user, Team $team, array $input): array
    {
        $projects = $this->scopeProjects($user, $team, $input['project'] ?? null);
        $tasks = $this->reportTasks($user, $team, $projects)->whereNull('completed_at');
        $risk = $input['risk'];
        $info = ['risk' => $risk, 'as_of_utc' => now()->toIso8601String()];
        if (isset($input['assignee'])) {
            $tasks->where('assignee_id', $this->assigneeId($user, $team, $input['assignee']));
        }
        if ($risk === 'overdue') {
            $tasks->where('due_date', '<', today()->toDateString());
        } elseif ($risk === 'stalled') {
            $days = (int) ($input['days'] ?? 14);
            $info['inactive_days_at_least'] = $days;
            $cutoff = now()->subDays($days);
            $tasks->where('updated_at', '<=', $cutoff)
                ->where(fn (Builder $q) => $q->whereNull('start_date')->orWhereDate('start_date', '<=', today()));
            foreach (['activities' => 'created_at', 'comments' => 'updated_at', 'subtasks' => 'updated_at', 'attachments' => 'created_at'] as $relation => $field) {
                $tasks->whereDoesntHave($relation, fn (Builder $q) => $q->where($field, '>', $cutoff))
                    ->withMax($relation, $field);
            }
        } else {
            if (! $team->hasFeature(TeamFeature::Gantt)) {
                return $info + ['unavailable' => 'Gantt dependencies are disabled. Blocked work cannot be assessed.'];
            }
            $blockers = $this->reportTasks($user, $team, $projects)->whereNull('completed_at')->select('tasks.id');
            $tasks->whereHas('dependencies', fn (Builder $q) => $q->whereIn('predecessor_id', $blockers))
                ->with(['dependencies' => fn ($q) => $q->whereIn('predecessor_id', $blockers)->with('predecessor:id,number,title')]);
        }

        $counts = (clone $tasks)->select('project_id')->selectRaw('count(*) as matches')->groupBy('project_id')->pluck('matches', 'project_id');
        $byProject = [];
        foreach ($projects as $project) {
            $byProject[$project->key] = (int) $counts->get($project->id, 0);
        }
        $examples = $tasks->with(['project:id,key', 'assignee:id,name'])
            ->orderByRaw('due_date IS NULL, due_date')->orderBy('id')->limit(self::LIMIT)->get();

        return $info + [
            'total' => array_sum($byProject),
            'by_project' => $byProject,
            'shown' => $examples->count(),
            'tasks' => $examples->map(function (Task $task) use ($risk) {
                $row = [
                    'key' => $this->taskKey($task->project->key, $task),
                    'title' => $task->title,
                    'assignee' => $task->assignee?->name,
                    'due_date' => $task->due_date?->toDateString(),
                    'priority' => $task->priority?->label(),
                ];
                if ($risk === 'blocked') {
                    $row['blocked_by'] = $task->dependencies->map(fn (TaskDependency $link) => [
                        'key' => $this->taskKey($task->project->key, $link->predecessor),
                        'title' => $link->predecessor->title,
                    ])->all();
                }
                if ($risk === 'stalled') {
                    $row['last_activity_utc'] = max(
                        $task->updated_at?->toDateTimeString(),
                        $task->getAttribute('activities_max_created_at'),
                        $task->getAttribute('comments_max_updated_at'),
                        $task->getAttribute('subtasks_max_updated_at'),
                        $task->getAttribute('attachments_max_created_at'),
                    );
                }

                return $row;
            })->all(),
        ];
    }
}
