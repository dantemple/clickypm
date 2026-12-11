<?php

namespace App\Assistant;

use App\Enums\TaskPriority;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A tool that would change something. It never makes the change: it works
 * out exactly what would be saved and hands that back, and the app shows it
 * to the person as a card to confirm or cancel.
 */
abstract class ProposalTool extends Tool
{
    /**
     * The kind of change, as stored on the proposal.
     *
     * @return 'create_task'|'update_task'|'add_comment'|'delete_task'|'edit_comment'|'remove_comment'
     */
    abstract public function type(): string;

    /**
     * A comment the person may edit or remove: one they can see, on a task
     * they can see, that they wrote themselves.
     *
     * @throws ValidationException
     */
    protected function ownComment(User $user, Team $team, int $id): Comment
    {
        $comment = Comment::query()
            ->whereKey($id)
            ->visibleTo($user->isClientOf($team))
            ->whereIn('task_id', $this->tasks($user, $team)->select('tasks.id'))
            ->with('user:id,name')
            ->first();

        if (! $comment) {
            throw ValidationException::withMessages(['comment_id' => "There is no comment {$id} that this person can see. Use get_task to find the comment's id."]);
        }

        if ($comment->user_id !== $user->id) {
            throw ValidationException::withMessages([
                'comment_id' => 'That comment was written by '.($comment->user->name ?? 'someone else').'. People can only edit or remove their own comments.',
            ]);
        }

        return $comment;
    }

    /**
     * The task fields both proposals can set, as the model gives them.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function fieldProperties(): array
    {
        return [
            'title' => ['type' => 'string', 'description' => 'A short title.'],
            'description' => ['type' => 'string', 'description' => 'Longer detail, in plain text.'],
            'assignee' => ['type' => 'string', 'description' => 'A member\'s name, "me" for the person asking, or "none" for nobody.'],
            'priority' => ['type' => 'string', 'enum' => ['urgent', 'high', 'normal', 'low', 'none']],
            'status' => ['type' => 'string', 'description' => 'One of the project\'s status names, such as "In progress" or "Done". Moving a task to a done status completes it.'],
            'due_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD, or "none" for no due date.'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function fieldRules(): array
    {
        return [
            'title' => ['sometimes', 'string', 'min:1', 'max:255'],
            'description' => ['sometimes', 'string', 'max:20000'],
            'assignee' => ['sometimes', 'string', 'max:100'],
            'priority' => ['sometimes', Rule::in(['urgent', 'high', 'normal', 'low', 'none'])],
            'status' => ['sometimes', 'string', 'max:100'],
            'due_date' => ['sometimes', 'string', 'regex:/^(\d{4}-\d{2}-\d{2}|none)$/i'],
        ];
    }

    /**
     * Turns the names the model gave into the ids and values a task stores.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    protected function fields(User $user, Team $team, Project $project, array $input): array
    {
        $fields = [];

        if (isset($input['title'])) {
            $fields['title'] = trim($input['title']);
        }

        if (isset($input['description'])) {
            $fields['description'] = trim($input['description']) ?: null;
        }

        if (isset($input['status'])) {
            $status = $project->statuses->first(fn ($status) => mb_strtolower($status->name) === mb_strtolower(trim($input['status'])));

            if (! $status) {
                throw ValidationException::withMessages([
                    'status' => "{$project->name} has no status \"{$input['status']}\". Its statuses are: ".$project->statuses->pluck('name')->join(', ').'.',
                ]);
            }

            $fields['status_id'] = $status->id;
        }

        if (isset($input['priority'])) {
            $fields['priority'] = TaskPriority::fromName($input['priority'])?->value;
        }

        if (isset($input['assignee'])) {
            $fields['assignee_id'] = $this->assigneeId($user, $team, $input['assignee']);
        }

        if (isset($input['due_date'])) {
            $fields['due_date'] = strtolower($input['due_date']) === 'none' ? null : $input['due_date'];
        }

        return $fields;
    }
}
