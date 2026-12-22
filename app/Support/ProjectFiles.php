<?php

namespace App\Support;

use App\Models\Attachment;
use App\Models\Comment;
use App\Models\DocumentEvent;
use App\Models\DocumentVersion;
use App\Models\Project;
use App\Models\ProjectDocument;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Every file in a project that the viewer may see, newest first: its own
 * documents, the files on its tasks and the screenshots in their comments.
 */
class ProjectFiles
{
    /**
     * @param  Project  $project  With its team loaded, as links need it.
     */
    public function __construct(private Project $project, private User $user, private bool $isClient) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        return collect([...$this->documents(), ...$this->attachments(), ...$this->screenshots()])
            ->sortByDesc('created_at')
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function documents(): array
    {
        return $this->project->documents()
            ->visibleTo($this->user, $this->project->team)
            ->with(['user:id,name', 'tags:id'])
            ->unless($this->isClient, fn ($query) => $query->addSelect([
                'task_generated' => ProjectDocument::renewalForExpiry()->selectRaw('1'),
            ])->with(['versions.user:id,name', 'events.user:id,name', 'allowedMembers:id', 'renewalTasks' => fn ($tasks) => $tasks->where('tasks.project_id', $this->project->id)->select(['tasks.id', 'number', 'title', 'completed_at'])]))
            ->latest('id')
            ->get()
            ->toBase()
            ->map(function (ProjectDocument $document) {
                $route = [$this->project->team, $this->project, $document];

                return [
                    'id' => "document-{$document->id}",
                    'source' => 'document',
                    'document_id' => $document->id,
                    'name' => $document->display_name ?? $document->name,
                    'original_name' => $document->name,
                    'pdf_url' => $document->mime_type === 'application/pdf' ? route('projects.documents.download', [...$route, 'pdf' => 1, 'v' => $document->version]) : null,
                    'category_id' => $document->category_id,
                    'tag_ids' => $document->tags->modelKeys(),
                    'expires_on' => $document->expires_on?->toDateString(),
                    ...($this->isClient ? [] : [
                        'version' => $document->version,
                        'archived_at' => $document->archived_at?->toIso8601String(),
                        'restricted' => $document->restricted,
                        'can_manage_access' => $document->mayManageAccess($this->user, $this->project->team),
                        'member_ids' => $document->allowedMembers->modelKeys(),
                        'versions' => $document->versions->map(fn (DocumentVersion $version) => [
                            ...$version->only(['id', 'name', 'version', 'size']),
                            'user' => $version->user?->name,
                            'uploaded_at' => $version->uploaded_at?->toIso8601String(),
                            'expires_on' => $version->expires_on?->toDateString(),
                            'url' => route('projects.documents.versions.download', [...$route, $version]),
                        ])->values(),
                        'events' => $document->events->map(fn (DocumentEvent $event) => [
                            'id' => $event->id, 'action' => $event->action, 'user' => $event->user?->name,
                            'at' => $event->created_at->toIso8601String(),
                        ])->values(),
                        'external_link' => $document->externalLink(),
                        'notes' => $document->notes,
                        'task_generated' => (bool) $document->getAttribute('task_generated'),
                        'renewal_mode' => $document->renewal_mode,
                        'renewals' => $document->renewalTasks->map(fn (Task $task) => [
                            ...$task->only(['id', 'title', 'number']),
                            'expires_on' => $task->getRelation('pivot')->expires_on,
                            'done' => $task->completed_at !== null,
                        ])->values(),
                        'remind_user_id' => $document->remind_user_id,
                        'remind_days' => $document->remind_days,
                        'reminded_at' => $document->reminded_at?->toIso8601String(),
                    ]),
                    'size' => $document->size,
                    'is_image' => str_starts_with((string) $document->mime_type, 'image/'),
                    'team_only' => ! $document->shared_with_clients,
                    'user' => $document->user?->only(['id', 'name']),
                    'task' => null,
                    'comment_id' => null,
                    'created_at' => ($document->version_uploaded_at ?? $document->created_at)?->toIso8601String(),
                    'download_url' => route('projects.documents.download', $route),
                    'preview_url' => $document->isPreviewable() ? route('projects.documents.preview', [...$route, 'v' => $document->version]) : null,
                ];
            })
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function attachments(): array
    {
        return Attachment::query()
            ->whereIn('task_id', $this->taskIds())
            ->with(['user:id,name', 'task:id,project_id,number,title'])
            ->latest('id')
            ->get()
            ->toBase()
            ->map(function (Attachment $attachment) {
                $attachment->task->setRelation('project', $this->project);
                $data = $attachment->toAttachmentData();

                return [
                    'id' => "attachment-{$attachment->id}",
                    'source' => 'attachment',
                    'document_id' => null,
                    'name' => $attachment->name,
                    'pdf_url' => $attachment->mime_type === 'application/pdf' ? $data['download_url'].'?pdf=1' : null,
                    'size' => $attachment->size,
                    'is_image' => str_starts_with((string) $attachment->mime_type, 'image/'),
                    'team_only' => false,
                    'user' => $data['user'],
                    'task' => $attachment->task->only(['id', 'number', 'title']),
                    'comment_id' => null,
                    'created_at' => $data['created_at'],
                    'download_url' => $data['download_url'],
                    'preview_url' => $data['preview_url'],
                ];
            })
            ->all();
    }

    /**
     * Screenshots are stored inside their comment, without a name or size.
     *
     * @return array<int, array<string, mixed>>
     */
    private function screenshots(): array
    {
        return Comment::query()
            ->whereNotNull('screenshots')
            ->whereIn('task_id', $this->taskIds())
            ->visibleTo($this->isClient)
            ->with(['user:id,name', 'task:id,project_id,number,title'])
            ->latest('id')
            ->get()
            ->toBase()
            ->flatMap(fn (Comment $comment) => collect($comment->screenshots)->keys()->map(function (int $index) use ($comment) {
                $url = route('projects.tasks.comments.screenshot', [$this->project->team, $this->project, $comment->task_id, $comment, $index]);

                return [
                    'id' => "screenshot-{$comment->id}-{$index}",
                    'source' => 'screenshot',
                    'document_id' => null,
                    'name' => "Screenshot on {$this->project->key}-{$comment->task->number}",
                    'size' => null,
                    'is_image' => true,
                    'team_only' => $comment->is_internal,
                    'user' => $comment->user?->only(['id', 'name']),
                    'task' => $comment->task->only(['id', 'number', 'title']),
                    'comment_id' => $comment->id,
                    'created_at' => $comment->created_at?->toIso8601String(),
                    'download_url' => $url,
                    'preview_url' => $url,
                ];
            }))
            ->all();
    }

    /**
     * The tasks the viewer may open. Ones in the trash drop out.
     *
     * @return Builder<Task>
     */
    private function taskIds(): Builder
    {
        return Task::query()
            ->select('tasks.id')
            ->where('project_id', $this->project->id)
            ->visibleTo($this->user, $this->isClient);
    }
}
