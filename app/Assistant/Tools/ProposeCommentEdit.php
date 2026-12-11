<?php

namespace App\Assistant\Tools;

use App\Assistant\ProposalTool;
use App\Models\AskAction;
use App\Models\Comment;
use App\Models\Team;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Proposes new wording for one of the person's own comments, for them to
 * confirm. Other people's comments can't be edited, here or in the app.
 */
class ProposeCommentEdit extends ProposalTool
{
    public function name(): string
    {
        return 'edit_comment';
    }

    public function type(): string
    {
        return AskAction::EDIT_COMMENT;
    }

    public function description(): string
    {
        return 'Propose rewording a comment that the person asking wrote themselves. This does not change it: they are shown the old and new wording and it is only saved if they confirm. '
            .'Find the comment and its id with get_task first; only comments marked "yours" can be edited. Give the whole new comment, in plain text.';
    }

    public function properties(): array
    {
        return [
            'comment_id' => ['type' => 'integer', 'description' => 'The comment\'s id, from get_task.'],
            'body' => ['type' => 'string', 'description' => 'The whole comment as it should now read, in plain text.'],
        ];
    }

    public function required(): array
    {
        return ['comment_id', 'body'];
    }

    public function rules(): array
    {
        return [
            'comment_id' => ['required', 'integer'],
            'body' => ['required', 'string', 'max:10000'],
        ];
    }

    protected function handle(User $user, Team $team, array $input): array
    {
        $comment = $this->ownComment($user, $team, (int) $input['comment_id']);
        $body = trim($input['body']);

        if ($body === '') {
            throw ValidationException::withMessages(['body' => 'The comment has no text. To take it away altogether, use remove_comment.']);
        }

        // The model sees mentions as plain "@Name". Put back the links for
        // anyone the comment already mentioned, so editing doesn't drop them.
        preg_match_all(Comment::MENTION_PATTERN, $comment->body, $mentions, PREG_SET_ORDER);

        foreach ($mentions as [$markup, $name]) {
            $body = str_replace('@'.$name, $markup, $body);
        }

        if ($body === $comment->body) {
            throw ValidationException::withMessages(['body' => 'That is what the comment already says.']);
        }

        return [
            'task_id' => $comment->task_id,
            'comment_id' => $comment->id,
            // What it said when this was proposed, to show and to check nothing changed since.
            'was' => $comment->body,
            'fields' => ['body' => $body],
        ];
    }
}
