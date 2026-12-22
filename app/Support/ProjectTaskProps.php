<?php

namespace App\Support;

use App\Enums\TaskPriority;
use App\Enums\TeamFeature;
use App\Enums\TeamRole;
use App\Enums\ViewType;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Status;
use App\Models\TaskActivity;
use App\Models\TaskDependency;
use App\Models\Team;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ProjectTaskProps
{
    /**
     * Ids of the workspace fields clients may see, once looked up.
     *
     * @var array<int, int>|null
     */
    private ?array $clientFieldIds = null;

    /** @return array<string, mixed> */
    public function forProject(Request $request, Team $current_team, Project $project, bool $panelOnly = false): array
    {
        Gate::authorize('view', $project);
        $user = $request->user();
        $isClient = $user->isClientOf($current_team);
        $openTask = $request->filled('task') ? $project->tasks()->visibleTo($user, $isClient)->find($request->integer('task')) : null;
        $customFields = $project->customFields()->visibleTo($isClient)->get();

        // The standalone sheet only needs other tasks for the dependency picker.
        $single = $panelOnly && ! $current_team->hasFeature(TeamFeature::Gantt);
        $tasks = fn (bool $requests) => $project->tasks()
            ->where('needs_triage', $requests)
            ->when($single, fn ($query) => $query->whereKey($openTask?->id))
            ->visibleTo($user, $isClient)
            ->with([
                'creator:id,name',
                'tags',
                'customFieldValues' => fn ($query) => $query->whereIn('custom_field_id', $customFields->modelKeys()),
            ])
            ->withCount([
                'comments' => fn ($query) => $query->visibleTo($isClient),
                'subtasks',
                'attachments',
                'subtasks as subtasks_done_count' => fn ($query) => $query->whereNotNull('completed_at'),
            ])
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->map->toTaskData();

        return [
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'key' => $project->key,
                'color' => $project->color,
                'description' => $project->description,
                'hidden_from_clients' => $project->hidden_from_clients,
                'archived_at' => $project->archived_at?->toIso8601String(),
                'canDelete' => $user->can('delete', $project),
            ],
            'canEdit' => $user->can('update', $project),
            'statuses' => $project->statuses->map(fn (Status $status) => $status->only(['id', 'name', 'color', 'is_done'])),
            'tags' => $project->tags()->withCount('tasks')->get()->map->toTagData(),
            'customFields' => $customFields->map->toFieldData(),
            'tasks' => fn () => $tasks(false),
            'requests' => fn () => $panelOnly ? [] : $tasks(true),
            // Links between the project's tasks, for the Gantt chart and the
            // task panel. Only the Gantt module uses them.
            'dependencies' => fn () => $current_team->hasFeature(TeamFeature::Gantt)
                ? TaskDependency::query()
                    ->whereHas('successor', fn ($query) => $query->where('project_id', $project->id))
                    ->whereHas('predecessor')
                    ->get()
                    ->map->toDependencyData()
                : [],
            'renewalDocument' => function () use ($openTask, $project, $current_team, $isClient, $user) {
                if (! $openTask || $isClient) {
                    return null;
                }
                $document = $project->documents()->visibleTo($user, $current_team)->whereHas('renewalTasks', fn ($tasks) => $tasks->whereKey($openTask->id))->first();
                if (! $document) {
                    return null;
                }
                $library = $project->views->firstWhere('type', ViewType::Documents);

                return [
                    'name' => $document->display_name ?? $document->name,
                    'url' => $library ? route('projects.views.show', [$current_team, $project, $library, 'document' => $document->id]) : route('projects.documents.download', [$current_team, $project, $document]),
                ];
            },
            'openTaskId' => $openTask?->id,
            'approval' => $current_team->hasFeature(TeamFeature::Approvals) ? $openTask?->approval : null,
            'sourceComment' => function () use ($openTask, $user, $isClient, $project) {
                if (! $openTask?->source_comment_id) {
                    return null;
                }
                $comment = Comment::visibleTo($isClient)
                    ->whereHas('task', fn ($query) => $query->where('project_id', $project->id)->visibleTo($user, $isClient))
                    ->with('user:id,name')->find($openTask->source_comment_id);

                return $comment ? ['id' => $comment->id, 'task_id' => $comment->task_id, 'author' => $comment->user?->name] : null;
            },
            'comments' => fn () => $openTask
                ? $openTask->comments()->visibleTo($isClient)->with(['user:id,name', 'linkedTasks:id,source_comment_id,number,title'])->get()->map->toCommentData()
                : [],
            'subtasks' => fn () => $openTask?->subtasks->map->toSubtaskData() ?? [],
            'attachments' => fn () => $openTask
                ? $openTask->setRelation('project', $project->setRelation('team', $current_team))
                    ->attachments()->with('user:id,name')->get()
                    ->each->setRelation('task', $openTask)
                    ->map->toAttachmentData()
                : [],
            'maxUploadMegabytes' => Attachment::MAX_KILOBYTES / 1024,
            'githubLinks' => fn () => $openTask && $current_team->hasFeature(TeamFeature::GitHub)
                ? $openTask->githubLinks->map->toLinkData()->values()
                : [],
            'activity' => fn () => $openTask
                ? $openTask->activities()->with('user:id,name')
                    ->unless($current_team->hasFeature(TeamFeature::Approvals), fn ($query) => $query->whereNotIn('type', ['approval_requested', 'approval_reset', 'approval_approved', 'approval_changes']))
                    ->get()
                    ->when($isClient, fn ($activities) => $activities->reject(
                        fn (TaskActivity $activity) => $this->hiddenFromClients($activity, $current_team),
                    ))
                    ->map->toActivityData()->values()
                : [],
            'members' => $current_team->members()
                ->orderBy('name')
                ->get()
                ->map(fn (User $member) => [
                    'id' => $member->id,
                    'name' => $member->name,
                    'email' => $isClient ? null : $member->email,
                    'avatar' => $member->avatar ?? null,
                    'isOwner' => $member->getRelation('pivot')->role === TeamRole::Owner,
                    'isClient' => $member->getRelation('pivot')->role === TeamRole::Client,
                ]),
            'priorities' => TaskPriority::options(),
        ];
    }

    /**
     * Whether a history entry is about a custom field clients can't see,
     * including fields that have since been deleted.
     */
    private function hiddenFromClients(TaskActivity $activity, Team $team): bool
    {
        if ($activity->type !== 'custom_field') {
            return false;
        }

        $this->clientFieldIds ??= $team->customFields()->visibleTo(true)->pluck('id')->all();

        return ! in_array($activity->data['field_id'] ?? null, $this->clientFieldIds, true);
    }
}
