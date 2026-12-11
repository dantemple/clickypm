<?php

namespace App\Models;

use App\Enums\TaskPriority;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A change the assistant proposed in a chat (a new task, changes to one,
 * deleting one, or adding, editing or removing a comment), waiting for the person to
 * confirm or cancel it. The payload is worked out and stored when it is
 * proposed, so confirming runs exactly what the card showed.
 *
 * @property int $id
 * @property int $ask_conversation_id
 * @property int|null $ask_message_id
 * @property 'create_task'|'update_task'|'add_comment'|'delete_task'|'edit_comment'|'remove_comment' $type
 * @property array{project_id?: int, task_id?: int, comment_id?: int, was?: string, fields: array<string, mixed>} $payload
 * @property 'pending'|'done'|'dismissed' $status
 * @property int|null $task_id
 */
#[Fillable(['ask_conversation_id', 'ask_message_id', 'type', 'payload', 'status', 'task_id'])]
class AskAction extends Model
{
    public const CREATE_TASK = 'create_task';

    public const UPDATE_TASK = 'update_task';

    public const ADD_COMMENT = 'add_comment';

    public const DELETE_TASK = 'delete_task';

    public const EDIT_COMMENT = 'edit_comment';

    public const REMOVE_COMMENT = 'remove_comment';

    public const PENDING = 'pending';

    public const DONE = 'done';

    public const DISMISSED = 'dismissed';

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::PENDING,
    ];

    /**
     * @return BelongsTo<AskConversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AskConversation::class, 'ask_conversation_id');
    }

    /**
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /**
     * The project a new task would go into.
     */
    public function project(): ?Project
    {
        return isset($this->payload['project_id']) ? Project::find($this->payload['project_id']) : null;
    }

    /**
     * The task this would change, or the one it made or changed.
     */
    public function subject(): ?Task
    {
        $id = $this->task_id ?? $this->payload['task_id'] ?? null;

        // Trashed ones included, so a card can still name a task that was since deleted.
        return $id ? Task::withTrashed()->with(['project' => fn ($query) => $query->withTrashed()])->find($id) : null;
    }

    /**
     * What the change is, in a few words: "Create a task in Website relaunch",
     * "Update WEB-42: Fix the footer" or "Comment on WEB-42: Fix the footer".
     */
    public function heading(): string
    {
        if ($this->type === self::CREATE_TASK) {
            return 'Create a task in '.($this->project()->name ?? 'a project that has gone');
        }

        $task = $this->subject();

        $verb = match ($this->type) {
            self::ADD_COMMENT => 'Comment on',
            self::DELETE_TASK => 'Delete',
            self::EDIT_COMMENT => 'Edit your comment on',
            self::REMOVE_COMMENT => 'Remove your comment on',
            default => 'Update',
        };

        return $task ? "{$verb} {$task->project->key}-{$task->number}: {$task->title}" : "{$verb} a task that has gone";
    }

    /**
     * Each field the change would set, worded for a person.
     *
     * @return list<array{label: string, value: string}>
     */
    public function changes(): array
    {
        if ($this->type === self::DELETE_TASK) {
            return [['label' => 'Goes to', 'value' => 'The trash, where it can be restored for '.Task::TRASH_DAYS.' days']];
        }

        // Mentions are stored as markup; a card shows them as plain "@Name".
        $plain = fn (mixed $body): string => (string) preg_replace(Comment::MENTION_PATTERN, '@$1', (string) $body);

        if ($this->type === self::EDIT_COMMENT) {
            return [
                ['label' => 'Was', 'value' => $plain($this->payload['was'] ?? '')],
                ['label' => 'Now', 'value' => $plain($this->payload['fields']['body'] ?? '')],
            ];
        }

        if ($this->type === self::REMOVE_COMMENT) {
            return [
                ['label' => 'Comment', 'value' => $plain($this->payload['was'] ?? '')],
                ['label' => 'Removed', 'value' => 'For good. A comment can\'t be restored.'],
            ];
        }

        $changes = [];

        foreach ($this->payload['fields'] as $field => $value) {
            $changes[] = match ($field) {
                'title' => ['label' => 'Title', 'value' => (string) $value],
                'description' => ['label' => 'Description', 'value' => filled($value) ? Str::limit((string) $value, 280) : 'None'],
                'status_id' => ['label' => 'Status', 'value' => Status::whereKey($value)->value('name') ?? 'A status that has gone'],
                'priority' => ['label' => 'Priority', 'value' => TaskPriority::tryFrom((int) $value)?->label() ?? 'None'],
                'assignee_id' => ['label' => 'Assignee', 'value' => $value ? (User::whereKey($value)->value('name') ?? 'Someone who has gone') : 'Nobody'],
                // Shown whole: what is on the card is what gets posted.
                'body' => ['label' => 'Comment', 'value' => (string) $value],
                'is_internal' => ['label' => 'Seen by', 'value' => $value ? 'The team only (an internal note)' : 'Everyone on the task, clients included'],
                'due_date' => ['label' => 'Due date', 'value' => $value ? CarbonImmutable::parse($value)->format('j M Y') : 'None'],
                default => ['label' => Str::headline($field), 'value' => (string) $value],
            };
        }

        return $changes;
    }

    /**
     * The card the Ask page shows for this change.
     *
     * @return array<string, mixed>
     */
    public function toActionData(): array
    {
        $task = $this->status === self::DONE ? $this->subject() : null;

        return [
            'id' => $this->id,
            'type' => $this->type,
            'status' => $this->status,
            'heading' => $this->heading(),
            'changes' => $this->changes(),
            // Where the finished task is, unless it is in the trash.
            'task' => $task && ! $task->trashed() ? [
                'key' => $task->project->key.'-'.$task->number,
                'url' => $task->url(),
            ] : null,
        ];
    }

    /**
     * What became of the proposal, for the model to read in later turns.
     */
    public function outcome(): string
    {
        $task = $this->status === self::DONE ? $this->subject() : null;

        return '[Proposed: '.$this->heading().'. '.match ($this->status) {
            self::DONE => 'The person confirmed it'.($task && $this->type === self::CREATE_TASK ? "; the new task is {$task->project->key}-{$task->number}." : '.'),
            self::DISMISSED => 'The person cancelled it.',
            default => 'The person has not confirmed or cancelled it yet.',
        }.']';
    }

    protected function casts(): array
    {
        return [
            'payload' => 'array',
        ];
    }
}
