<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Models\TaskActivity;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * What has happened to tasks lately: created, moved, assigned, finished.
 */
class RecentActivity extends Tool
{
    public const LIMIT = 100;

    public function name(): string
    {
        return 'recent_activity';
    }

    public function description(): string
    {
        return 'List what changed on tasks over the last few days: tasks created, status changes, reassignments, due date changes and completions, newest first. '
            .'Use it for "what happened this week" or "what did the team finish". Returns up to '.self::LIMIT.' changes.';
    }

    public function properties(): array
    {
        return [
            'days' => ['type' => 'integer', 'description' => 'How many days back to look, 1 to 30. Defaults to 7.'],
            'project' => ['type' => 'string', 'description' => 'Only this project, by key such as WEB.'],
        ];
    }

    public function rules(): array
    {
        return [
            'days' => ['sometimes', 'integer', 'min:1', 'max:30'],
            'project' => ['sometimes', 'string', 'max:100'],
        ];
    }

    protected function handle(User $user, Team $team, array $input): array
    {
        $days = (int) ($input['days'] ?? 7);
        $visible = $this->tasks($user, $team)
            ->when(isset($input['project']), fn (Builder $query) => $query
                ->whereHas('project', fn (Builder $query) => $query->whereRaw('LOWER(projects.key) = ?', [mb_strtolower(trim($input['project']))])));

        $activities = TaskActivity::query()
            ->whereIn('task_id', $visible->select('tasks.id'))
            ->where('created_at', '>=', now()->subDays($days)->startOfDay())
            ->with(['user:id,name', 'task:id,project_id,number,title', 'task.project:id,key'])
            ->latest()
            ->latest('id')
            ->limit(self::LIMIT)
            ->get();

        return [
            'since' => now()->subDays($days)->toDateString(),
            'changes' => $activities->map(fn (TaskActivity $activity) => array_filter([
                'on' => $activity->created_at?->toDateString(),
                'by' => $activity->user?->name,
                'task' => $activity->task->project->key.'-'.$activity->task->number,
                'title' => $activity->task->title,
                'what' => $activity->type,
                'details' => $activity->data,
            ]))->all(),
        ];
    }
}
