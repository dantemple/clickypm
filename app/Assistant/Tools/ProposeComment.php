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
 * Proposes a comment on a task for the person to confirm. Once confirmed
 * it is posted under their name.
 */
class ProposeComment extends ProposalTool
{
    public function name(): string
    {
        return 'add_comment';
    }

    public function type(): string
    {
        return AskAction::ADD_COMMENT;
    }

    public function description(): string
    {
        return 'Propose adding a comment to a task. This does not post it: the person is shown a card with the wording and it is only posted, under their own name, if they confirm. '
            .'Use it only when the person has asked for a comment to be added. Write it in plain text, as they would say it. Call it once per comment.';
    }

    public function properties(): array
    {
        return [
            'key' => ['type' => 'string', 'description' => 'The task key, such as WEB-42.'],
            'body' => ['type' => 'string', 'description' => 'The comment, in plain text.'],
            'internal' => ['type' => 'boolean', 'description' => 'True for an internal note that the workspace\'s clients cannot see. Defaults to false: everyone who can open the task sees it, clients included.'],
        ];
    }

    public function required(): array
    {
        return ['key', 'body'];
    }

    public function rules(): array
    {
        return [
            'key' => ['required', 'string', 'max:30'],
            'body' => ['required', 'string', 'max:10000'],
            'internal' => ['sometimes', 'boolean'],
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

        if (trim($input['body']) === '') {
            throw ValidationException::withMessages(['body' => 'The comment has no text.']);
        }

        return [
            'task_id' => $task->id,
            'fields' => [
                'body' => trim($input['body']),
                'is_internal' => (bool) ($input['internal'] ?? false),
            ],
        ];
    }
}
