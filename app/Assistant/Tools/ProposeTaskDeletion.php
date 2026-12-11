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
 * Proposes deleting a task for the person to confirm. As everywhere in
 * the app, deleting moves it to the trash, where it can be restored.
 */
class ProposeTaskDeletion extends ProposalTool
{
    public function name(): string
    {
        return 'delete_task';
    }

    public function type(): string
    {
        return AskAction::DELETE_TASK;
    }

    public function description(): string
    {
        return 'Propose deleting a task. This does not delete it: the person is shown a card and the task is only moved to the trash, where it can be restored for a while, if they confirm. '
            .'Use it only when the person has plainly asked for that task to be deleted. Call it once per task.';
    }

    public function properties(): array
    {
        return [
            'key' => ['type' => 'string', 'description' => 'The task key, such as WEB-42.'],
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
        ];
    }

    protected function handle(User $user, Team $team, array $input): array
    {
        $reference = TaskReference::parse($input['key']);

        $task = $reference
            ? $this->tasks($user, $team)
                ->where('number', $reference->number)
                ->whereHas('project', fn (Builder $query) => $query->where('key', $reference->key))
                ->first()
            : null;

        if (! $task) {
            throw ValidationException::withMessages(['key' => "There is no task {$input['key']} that this person can see."]);
        }

        return [
            'task_id' => $task->id,
            'fields' => [],
        ];
    }
}
