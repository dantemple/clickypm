<?php

namespace App\Assistant;

use App\Models\Project;
use App\Models\Task;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/** Shared scope for staff reports. Resolve ambiguous names before adding up figures. */
abstract class ReportTool extends Tool
{
    /** @var array<string,int> */
    private array $projectIds = [];

    /** @var array<string,int> */
    private array $taskIds = [];

    // Keep stable link targets alongside the snapshot, outside the model's context.
    protected function taskKey(string $projectKey, Task $task): string
    {
        $key = $projectKey.'-'.$task->number;
        $this->taskIds[$key] = $task->id;

        return $key;
    }

    /**
     * @param  array<string,mixed>  $result
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    public function snapshot(array $result, array $input): array
    {
        return [
            'type' => $this->name(),
            'scope' => array_intersect_key($input, array_flip(['project', 'assignee'])),
            'projectIds' => $this->projectIds,
            'taskIds' => $this->taskIds,
            'data' => $result,
        ];
    }

    public function properties(): array
    {
        return [
            'project' => ['type' => 'string', 'description' => 'Optional active project key or name. Omit for the whole workspace.'],
        ];
    }

    public function rules(): array
    {
        return ['project' => ['sometimes', 'required', 'string', 'max:100']];
    }

    /** @return Collection<int, Project> */
    protected function scopeProjects(User $user, Team $team, ?string $name): Collection
    {
        if (! $user->belongsToTeam($team) || $user->isClientOf($team)) {
            throw ValidationException::withMessages(['workspace' => 'Reports are only available to staff in this workspace.']);
        }
        $projects = $name === null
            ? $this->projects($user, $team)->orderBy('name')->get(['id', 'key', 'name'])
            : $this->matchingProjects($user, $team, $name);
        if ($name !== null && $projects->count() > 1) {
            throw ValidationException::withMessages(['project' => 'Multiple projects match. Ask which project key to use: '.$projects->pluck('key')->join(', ')]);
        }

        $this->projectIds = $projects->pluck('id', 'key')->all();
        $this->taskIds = [];

        return $projects;
    }

    /**
     * @param  Collection<int, Project>  $projects
     * @return Builder<Task>
     */
    protected function reportTasks(User $user, Team $team, Collection $projects): Builder
    {
        return $this->tasks($user, $team)->whereIn('project_id', $projects->modelKeys())->where('needs_triage', false)->whereNull('declined_at');
    }
}
