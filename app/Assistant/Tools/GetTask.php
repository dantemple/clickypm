<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Models\Comment;
use App\Models\Subtask;
use App\Models\Task;
use App\Models\TaskActivity;
use App\Models\TaskDependency;
use App\Models\Team;
use App\Models\User;
use App\Support\TaskReference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Everything about one task: its description, subtasks, comments, what it
 * is waiting on and what has happened to it lately.
 */
class GetTask extends Tool
{
    public function name(): string
    {
        return 'get_task';
    }

    public function description(): string
    {
        return 'Read one task in full by its key, such as WEB-42: description, subtasks, comments, the tasks it depends on and its recent history. '
            .'Use it to summarise a task or to answer questions about the discussion on it.';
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
                ->with(['project:id,team_id,name,key', 'status:id,name', 'assignee:id,name', 'creator:id,name', 'tags'])
                ->first()
            : null;

        if (! $task) {
            throw ValidationException::withMessages(['key' => "There is no task {$input['key']} that this person can see."]);
        }

        $isClient = $user->isClientOf($team);
        $visible = $this->tasks($user, $team)->with('project:id,key');

        return [
            ...$this->row($task),
            'description' => $task->description ? Str::limit($task->description, 4000) : null,
            'created_by' => $task->creator?->name,
            'created_at' => $task->created_at?->toDateString(),
            'completed_at' => $task->completed_at?->toDateString(),
            'progress_percent' => $task->progress,
            'subtasks' => $task->subtasks->map(fn (Subtask $subtask) => [
                'title' => $subtask->title,
                'done' => $subtask->completed_at !== null,
                'due_date' => $subtask->due_date?->toDateString(),
            ])->all(),
            'waiting_on' => $this->linked($visible, $task->dependencies()->pluck('predecessor_id')->all()),
            'blocking' => $this->linked($visible, TaskDependency::where('predecessor_id', $task->id)->pluck('successor_id')->all()),
            // The latest comments, oldest first.
            'comments' => $task->comments()
                ->visibleTo($isClient)
                ->with('user:id,name')
                ->reorder()
                ->latest()
                ->latest('id')
                ->limit(30)
                ->get()
                ->reverse()
                ->map(fn (Comment $comment) => array_filter([
                    'id' => $comment->id,
                    'by' => $comment->user?->name,
                    // Only their own comments can be edited or removed.
                    'yours' => $comment->user_id === $user->id,
                    'on' => $comment->created_at?->toDateString(),
                    'internal_note' => $comment->is_internal,
                    'text' => Str::limit($comment->plainBody(), 1500),
                ]))
                ->values()
                ->all(),
            'history' => $task->activities()
                ->with('user:id,name')
                ->reorder()
                ->latest()
                ->latest('id')
                ->limit(20)
                ->get()
                ->reverse()
                ->map(fn (TaskActivity $activity) => array_filter([
                    'on' => $activity->created_at?->toDateString(),
                    'by' => $activity->user?->name,
                    'what' => $activity->type,
                    'details' => $activity->data,
                ]))
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  Builder<Task>  $visible
     * @param  array<int, int>  $ids
     * @return array<int, array<string, mixed>>
     */
    private function linked(Builder $visible, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return (clone $visible)
            ->whereKey($ids)
            ->get()
            ->map(fn (Task $task) => [
                'key' => $task->project->key.'-'.$task->number,
                'title' => $task->title,
                'done' => $task->completed_at !== null,
            ])
            ->all();
    }
}
