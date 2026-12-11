<?php

namespace App\Assistant\Tools;

use App\Assistant\ProposalTool;
use App\Models\AskAction;
use App\Models\Team;
use App\Models\User;

/**
 * Proposes removing one of the person's own comments, for them to
 * confirm. Unlike a task, a removed comment is gone for good.
 */
class ProposeCommentRemoval extends ProposalTool
{
    public function name(): string
    {
        return 'remove_comment';
    }

    public function type(): string
    {
        return AskAction::REMOVE_COMMENT;
    }

    public function description(): string
    {
        return 'Propose removing a comment that the person asking wrote themselves. This does not remove it: they are shown the comment and it is only removed if they confirm. Removal is permanent, with no trash to restore it from. '
            .'Find the comment and its id with get_task first; only comments marked "yours" can be removed. Use it only when the person has plainly asked for that comment to go.';
    }

    public function properties(): array
    {
        return [
            'comment_id' => ['type' => 'integer', 'description' => 'The comment\'s id, from get_task.'],
        ];
    }

    public function required(): array
    {
        return ['comment_id'];
    }

    public function rules(): array
    {
        return [
            'comment_id' => ['required', 'integer'],
        ];
    }

    protected function handle(User $user, Team $team, array $input): array
    {
        $comment = $this->ownComment($user, $team, (int) $input['comment_id']);

        return [
            'task_id' => $comment->task_id,
            'comment_id' => $comment->id,
            // What it said when this was proposed, to show and to check nothing changed since.
            'was' => $comment->body,
            'fields' => [],
        ];
    }
}
