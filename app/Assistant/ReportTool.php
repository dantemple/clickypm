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
        if ($name === null) {
            return $this->projects($user, $team)->orderBy('name')->get(['id', 'key', 'name']);
        }
        $projects = $this->matchingProjects($user, $team, $name);
        if ($projects->count() > 1) {
            throw ValidationException::withMessages(['project' => 'Multiple projects match. Ask which project key to use: '.$projects->pluck('key')->join(', ')]);
        }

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
