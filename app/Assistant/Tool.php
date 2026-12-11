<?php

namespace App\Assistant;

use App\Models\Project;
use App\Models\Task;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Something the assistant can look up in a workspace. Every tool is
 * read-only and is handed the person asking and their workspace by the app,
 * never by the model, so it can only ever return what that person could
 * open themselves.
 */
abstract class Tool
{
    abstract public function name(): string;

    /**
     * Tells the model what the tool is for and when to reach for it.
     */
    abstract public function description(): string;

    /**
     * The JSON Schema properties of the tool's input, keyed by name.
     *
     * @return array<string, array<string, mixed>>
     */
    abstract public function properties(): array;

    /**
     * Validation rules for the input, which the model writes and so can get wrong.
     *
     * @return array<string, mixed>
     */
    abstract public function rules(): array;

    /**
     * @param  array<string, mixed>  $input  Already validated against rules().
     * @return array<string, mixed>
     */
    abstract protected function handle(User $user, Team $team, array $input): array;

    /**
     * Names of the inputs the model must always give.
     *
     * @return array<int, string>
     */
    public function required(): array
    {
        return [];
    }

    /**
     * The tool as the Claude API wants it described.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => $this->description(),
            'inputSchema' => [
                'type' => 'object',
                'properties' => (object) $this->properties(),
                'required' => $this->required(),
                'additionalProperties' => false,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function run(User $user, Team $team, array $input): array
    {
        return $this->handle($user, $team, Validator::make($input, $this->rules())->validate());
    }

    /**
     * The workspace's live projects that this person may see.
     *
     * @return Builder<Project>
     */
    protected function projects(User $user, Team $team): Builder
    {
        return Project::query()
            ->where('team_id', $team->id)
            ->active()
            ->visibleTo($user->isClientOf($team));
    }

    /**
     * The tasks in those projects that this person may see.
     *
     * @return Builder<Task>
     */
    protected function tasks(User $user, Team $team): Builder
    {
        $isClient = $user->isClientOf($team);

        return Task::query()
            ->whereHas('project', fn (Builder $query) => $query->where('team_id', $team->id)->active()->visibleTo($isClient))
            ->visibleTo($user, $isClient);
    }

    /**
     * One task as a short row. Expects project, status, assignee and tags to be loaded.
     *
     * @return array<string, mixed>
     */
    protected function row(Task $task): array
    {
        return array_filter([
            'key' => $task->project->key.'-'.$task->number,
            'title' => $task->title,
            'project' => $task->project->name,
            'status' => $task->status->name,
            'done' => $task->completed_at !== null,
            'assignee' => $task->assignee?->name,
            'priority' => $task->priority?->label(),
            'start_date' => $task->start_date?->toDateString(),
            'due_date' => $task->due_date?->toDateString(),
            'tags' => $task->tags->pluck('name')->all(),
            'is_milestone' => $task->is_milestone,
            // A client's request that nobody has accepted as a task yet.
            'awaiting_triage' => $task->needs_triage,
        ], fn (mixed $value) => $value !== null && $value !== [] && $value !== false) + ['done' => $task->completed_at !== null];
    }
}
