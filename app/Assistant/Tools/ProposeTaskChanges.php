<?php

namespace App\Assistant\Tools;

use App\Assistant\ProposalTool;
use App\Models\AskAction;
use App\Models\Team;
use App\Models\User;
use App\Support\TaskReference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Proposes changes to an existing task for the person to confirm.
 */
class ProposeTaskChanges extends ProposalTool
{
    public function name(): string
    {
        return 'update_task';
    }

    public function type(): string
    {
        return AskAction::UPDATE_TASK;
    }

    public function description(): string
    {
        return 'Propose changes to an existing task: its title, description, assignee, priority, status or due date. This does not change it: the person is shown a card with the changes and they are only saved if they confirm. '
            .'Use it only when the person has asked for the change. Give only the fields that should change. Call it once per task.';
    }

    public function properties(): array
    {
        return [
            'key' => ['type' => 'string', 'description' => 'The task key, such as WEB-42.'],
            ...$this->fieldProperties(),
        ];
    }

    public function required(): array
    {
        return ['key'];
    }

    public function rules(): array
    {
        return [
            'key' => ['required', 'string', 'max:30'],
            ...$this->fieldRules(),
        ];
    }

    protected function handle(User $user, Team $team, array $input): array
    {
        $reference = TaskReference::parse($input['key']);

        $task = $reference
            ? $this->tasks($user, $team)
                ->where('number', $reference->number)
                ->whereHas('project', fn (Builder $query) => $query->where('key', $reference->key))
                ->with('project.statuses')
                ->first()
            : null;

        if (! $task) {
            throw ValidationException::withMessages(['key' => "There is no task {$input['key']} that this person can see."]);
        }

        $fields = $this->fields($user, $team, $task->project, $input);

        if ($fields === []) {
            throw ValidationException::withMessages(['key' => 'Say what should change: give at least one of title, description, assignee, priority, status or due_date.']);
        }

        return [
            'task_id' => $task->id,
            'fields' => $fields,
        ];
    }
}
