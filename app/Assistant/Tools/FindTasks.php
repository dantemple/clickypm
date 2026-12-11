<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Enums\TaskPriority;
use App\Models\Task;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Lists tasks across the workspace by who has them, when they're due, their
 * status, priority, tag or project.
 */
class FindTasks extends Tool
{
    /**
     * Rows returned at most; the total is always reported alongside.
     */
    public const LIMIT = 50;

    public function name(): string
    {
        return 'find_tasks';
    }

    public function description(): string
    {
        return 'List tasks across the workspace, filtered by any mix of project, assignee, due date, status, priority and tag. '
            .'Use it for questions like what is overdue, what someone is working on, or what is unassigned. '
            .'Every filter is optional and they combine with AND. Open tasks only unless "state" says otherwise. '
            .'Returns up to '.self::LIMIT.' tasks, soonest due first, plus the total number that matched.';
    }

    public function properties(): array
    {
        return [
            'project' => ['type' => 'string', 'description' => 'A project key such as WEB, or its name.'],
            'assignee' => ['type' => 'string', 'description' => 'A member\'s name, "me" for the person asking, or "none" for unassigned tasks.'],
            'state' => ['type' => 'string', 'enum' => ['open', 'done', 'any'], 'description' => 'Defaults to open.'],
            'status' => ['type' => 'string', 'description' => 'A status name, such as "In progress" or "Review".'],
            'priority' => ['type' => 'string', 'enum' => ['urgent', 'high', 'normal', 'low', 'none']],
            'tag' => ['type' => 'string', 'description' => 'A tag name.'],
            'due' => ['type' => 'string', 'enum' => ['overdue', 'today', 'next_7_days', 'none'], 'description' => '"none" means no due date.'],
            'due_from' => ['type' => 'string', 'description' => 'Earliest due date, YYYY-MM-DD.'],
            'due_to' => ['type' => 'string', 'description' => 'Latest due date, YYYY-MM-DD.'],
            'requests_only' => ['type' => 'boolean', 'description' => 'Only client requests still awaiting triage. They are left out otherwise.'],
        ];
    }

    public function rules(): array
    {
        return [
            'project' => ['sometimes', 'string', 'max:100'],
            'assignee' => ['sometimes', 'string', 'max:100'],
            'state' => ['sometimes', Rule::in(['open', 'done', 'any'])],
            'status' => ['sometimes', 'string', 'max:100'],
            'priority' => ['sometimes', Rule::in(['urgent', 'high', 'normal', 'low', 'none'])],
            'tag' => ['sometimes', 'string', 'max:100'],
            'due' => ['sometimes', Rule::in(['overdue', 'today', 'next_7_days', 'none'])],
            'due_from' => ['sometimes', 'date_format:Y-m-d'],
            'due_to' => ['sometimes', 'date_format:Y-m-d'],
            'requests_only' => ['sometimes', 'boolean'],
        ];
    }

    protected function handle(User $user, Team $team, array $input): array
    {
        $today = today()->toDateString();
        $state = $input['state'] ?? 'open';

        $query = $this->tasks($user, $team)
            ->where('needs_triage', (bool) ($input['requests_only'] ?? false))
            ->when($state === 'open', fn (Builder $query) => $query->whereNull('completed_at'))
            ->when($state === 'done', fn (Builder $query) => $query->whereNotNull('completed_at'));

        if (isset($input['project'])) {
            $query->whereIn('project_id', $this->projectIds($user, $team, $input['project']));
        }

        if (isset($input['assignee'])) {
            $assigneeId = $this->assigneeId($user, $team, $input['assignee']);
            $assigneeId === null ? $query->whereNull('assignee_id') : $query->where('assignee_id', $assigneeId);
        }

        if (isset($input['status'])) {
            $query->whereHas('status', fn (Builder $query) => $query->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($input['status']))]));
        }

        if (isset($input['priority'])) {
            $priority = TaskPriority::fromName($input['priority']);
            $priority ? $query->where('priority', $priority->value) : $query->whereNull('priority');
        }

        if (isset($input['tag'])) {
            $query->whereHas('tags', fn (Builder $query) => $query->whereRaw('LOWER(tags.name) = ?', [mb_strtolower(trim($input['tag']))]));
        }

        match ($input['due'] ?? null) {
            // Finished tasks are never overdue, whatever "state" asks for.
            'overdue' => $query->where('due_date', '<', $today)->whereNull('completed_at'),
            'today' => $query->whereDate('due_date', $today),
            'next_7_days' => $query->whereBetween('due_date', [$today, today()->addDays(6)->toDateString()]),
            'none' => $query->whereNull('due_date'),
            default => null,
        };

        $query
            ->when(isset($input['due_from']), fn (Builder $query) => $query->where('due_date', '>=', $input['due_from']))
            ->when(isset($input['due_to']), fn (Builder $query) => $query->where('due_date', '<=', $input['due_to']));

        $total = (clone $query)->count();

        $tasks = $query
            ->with(['project:id,team_id,name,key', 'status:id,name', 'assignee:id,name', 'tags'])
            ->orderByRaw('due_date IS NULL, due_date')
            ->orderByRaw('priority IS NULL, priority')
            ->orderBy('id')
            ->limit(self::LIMIT)
            ->get();

        return [
            'total' => $total,
            'shown' => $tasks->count(),
            'tasks' => $tasks->map(fn (Task $task) => $this->row($task))->all(),
        ];
    }

    /**
     * @return array<int, int>
     */
    private function projectIds(User $user, Team $team, string $project): array
    {
        $term = mb_strtolower(trim($project));
        $projects = $this->projects($user, $team)->get(['id', 'name', 'key']);

        $matches = $projects->filter(fn ($candidate) => mb_strtolower($candidate->key) === $term || mb_strtolower($candidate->name) === $term);

        if ($matches->isEmpty()) {
            $matches = $projects->filter(fn ($candidate) => str_contains(mb_strtolower($candidate->name), $term));
        }

        if ($matches->isEmpty()) {
            throw ValidationException::withMessages([
                'project' => 'No project matches "'.$project.'". The projects are: '.$projects->map(fn ($candidate) => "{$candidate->key} ({$candidate->name})")->join(', ').'.',
            ]);
        }

        return $matches->modelKeys();
    }

    /**
     * The member a name refers to, or null for "nobody".
     */
    private function assigneeId(User $user, Team $team, string $assignee): ?int
    {
        $term = mb_strtolower(trim($assignee));

        if ($term === 'me') {
            return $user->id;
        }

        if (in_array($term, ['none', 'nobody', 'unassigned'], true)) {
            return null;
        }

        $members = $team->members()->get(['users.id', 'users.name']);

        $matches = $members->filter(fn (User $member) => mb_strtolower($member->name) === $term);

        if ($matches->isEmpty()) {
            $matches = $members->filter(fn (User $member) => str_contains(mb_strtolower($member->name), $term));
        }

        if ($matches->count() !== 1) {
            throw ValidationException::withMessages([
                'assignee' => ($matches->isEmpty() ? 'Nobody' : 'More than one person')." matches \"{$assignee}\". The members are: ".$members->pluck('name')->join(', ').'.',
            ]);
        }

        return $matches->first()->id;
    }
}
