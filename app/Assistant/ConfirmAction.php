<?php

namespace App\Assistant;

use App\Actions\Tasks\CreateTask;
use App\Actions\Tasks\PostComment;
use App\Actions\Tasks\SendTaskNotifications;
use App\Actions\Tasks\SyncCommentMentions;
use App\Actions\Tasks\UpdateTask;
use App\Enums\TaskPriority;
use App\Models\AskAction;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Carries out a change the assistant proposed, once the person has
 * confirmed it. It goes through the same actions and checks as the task
 * form, as that person, so it can do nothing they couldn't do by hand.
 */
class ConfirmAction
{
    public function __construct(
        private CreateTask $createTask,
        private UpdateTask $updateTask,
        private PostComment $postComment,
        private SyncCommentMentions $mentions,
        private SendTaskNotifications $notifications,
    ) {}

    /**
     * @throws ValidationException When the change no longer makes sense, such as a status that has since been deleted.
     */
    public function handle(User $user, AskAction $action): AskAction
    {
        return DB::transaction(function () use ($user, $action) {
            // Two clicks, or two tabs, must not make two tasks or post twice.
            $action = AskAction::query()->lockForUpdate()->findOrFail($action->id);

            if ($action->status !== AskAction::PENDING) {
                throw ValidationException::withMessages(['action' => 'This has already been '.($action->status === AskAction::DONE ? 'done' : 'cancelled').'.']);
            }

            $team = $action->conversation->team;
            $projects = Project::query()->where('team_id', $team->id)->active();

            if ($action->type === AskAction::CREATE_TASK) {
                $project = $projects->find($action->payload['project_id'] ?? null);
                $task = null;
            } else {
                $task = Task::query()->whereIn('project_id', $projects->select('id'))->find($action->payload['task_id'] ?? null);
                $project = $task?->project;
            }

            if (! $project instanceof Project) {
                throw ValidationException::withMessages(['action' => 'The '.($action->type === AskAction::CREATE_TASK ? 'project' : 'task').' this was for is no longer there.']);
            }

            if ($action->type === AskAction::ADD_COMMENT && $task) {
                // Commenting needs only what the comment box needs: being able to open the task.
                Gate::forUser($user)->authorize('view', $task);

                $comment = Validator::make($action->payload['fields'], [
                    'body' => ['required', 'string', 'max:10000'],
                    'is_internal' => ['sometimes', 'boolean'],
                ])->validate();

                $this->postComment->handle($user, $task, $comment['body'], (bool) ($comment['is_internal'] ?? false));
            } elseif (in_array($action->type, [AskAction::EDIT_COMMENT, AskAction::REMOVE_COMMENT], true) && $task) {
                Gate::forUser($user)->authorize('view', $task);

                $comment = $this->ownComment($user, $task, $action);

                if ($action->type === AskAction::REMOVE_COMMENT) {
                    $comment->delete();
                } else {
                    $edit = Validator::make($action->payload['fields'], ['body' => ['required', 'string', 'max:10000']])->validate();

                    // As the comment box does: mark it edited and tell anyone newly mentioned.
                    $comment->update(['body' => $edit['body'], 'edited_at' => now()]);
                    $this->notifications->commentMentioned($comment, $this->mentions->handle($comment));
                }
            } elseif ($action->type === AskAction::DELETE_TASK && $task) {
                Gate::forUser($user)->authorize('update', $project);

                // The same as the app's own delete: into the trash, restorable.
                $task->moveToTrash($user);
            } else {
                Gate::forUser($user)->authorize('update', $project);

                $fields = $this->validated($project, $task, $action->payload['fields']);

                $task = $task
                    ? $this->updateTask->handle($user, $task, $fields)
                    : $this->createTask->handle($user, $project, $fields);
            }

            $action->update(['status' => AskAction::DONE, 'task_id' => $task->id]);

            return $action;
        });
    }

    /**
     * The comment a proposal was about, provided it is still the person's
     * own and still says what the card showed.
     *
     * @throws ValidationException
     */
    private function ownComment(User $user, Task $task, AskAction $action): Comment
    {
        $comment = $task->comments()->whereKey($action->payload['comment_id'] ?? null)->first();

        if (! $comment) {
            throw ValidationException::withMessages(['action' => 'That comment is no longer there.']);
        }

        // Only its author may change a comment, as in the app.
        abort_unless($comment->user_id === $user->id, 403);

        if ($comment->body !== ($action->payload['was'] ?? null)) {
            throw ValidationException::withMessages(['action' => 'The comment has been changed since this was put forward. Ask again to work from how it reads now.']);
        }

        return $comment;
    }

    /**
     * The same rules as the task form, for the fields a proposal can set.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function validated(Project $project, ?Task $task, array $fields): array
    {
        $validated = Validator::make($fields, [
            'title' => [$task ? 'sometimes' : 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'status_id' => ['sometimes', 'integer', Rule::exists('statuses', 'id')->where('project_id', $project->id)],
            'priority' => ['sometimes', 'nullable', Rule::enum(TaskPriority::class)],
            'assignee_id' => ['sometimes', 'nullable', 'integer', Rule::exists('team_members', 'user_id')->where('team_id', $project->team_id)],
            'due_date' => ['sometimes', 'nullable', 'date'],
        ], [
            'status_id.exists' => 'That status is no longer in the project.',
            'assignee_id.exists' => 'That person is no longer in the workspace.',
        ])->validate();

        $start = $task?->start_date?->toDateString();

        if ($start && isset($validated['due_date']) && $start > $validated['due_date']) {
            throw ValidationException::withMessages(['due_date' => 'The due date would fall before the task\'s start date.']);
        }

        return $validated;
    }
}
