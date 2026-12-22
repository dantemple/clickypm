<?php

namespace App\Http\Controllers\Projects;

use App\Enums\TaskPriority;
use App\Enums\TeamFeature;
use App\Enums\TeamRole;
use App\Enums\ViewType;
use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Project;
use App\Models\ProjectView;
use App\Models\Status;
use App\Models\TaskActivity;
use App\Models\TaskDependency;
use App\Models\Team;
use App\Models\User;
use App\Support\ProjectFiles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ProjectViewController extends Controller
{
    /**
     * Columns a table view can show or sort by.
     */
    private const COLUMNS = ['status', 'assignee', 'priority', 'tags', 'due_date', 'created_at'];

    /**
     * Ids of the workspace fields clients may see, once looked up.
     *
     * @var array<int, int>|null
     */
    private ?array $clientFieldIds = null;

    /**
     * Show a project through one of its saved views.
     */
    public function show(Request $request, Team $current_team, Project $project, ProjectView $view): Response|RedirectResponse
    {
        Gate::authorize('view', $project);

        // Views of a module that's switched off stay stored but aren't shown.
        if (! $view->availableFor($current_team)) {
            return to_route('projects.show', [$current_team, $project, ...$request->only('task', 'comment')]);
        }

        $user = $request->user();
        $isClient = $user->isClientOf($current_team);
        $openTask = $request->filled('task') ? $project->tasks()->visibleTo($user, $isClient)->find($request->integer('task')) : null;
        $customFields = $project->customFields()->visibleTo($isClient)->get();

        $tasks = fn (bool $requests) => $project->tasks()
            ->where('needs_triage', $requests)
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

        return Inertia::render('projects/show', [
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
            // The GitHub module's settings for this project, for its dialog.
            'github' => fn () => $current_team->hasFeature(TeamFeature::GitHub) && $user->can('update', $project)
                ? [
                    'connected' => $current_team->githubInstallation !== null,
                    'repositories' => $current_team->githubInstallation?->repositories->map->toRepositoryData()->values() ?? [],
                    'repository_ids' => $project->githubRepositories()->pluck('github_repositories.id'),
                    'opened_status_id' => $project->github_opened_status_id,
                    'merged_status_id' => $project->github_merged_status_id,
                ]
                : null,
            'canEdit' => $user->can('update', $project),
            'views' => $project->views->filter(fn (ProjectView $view) => $view->availableFor($current_team))->values()->map->toViewData(),
            'view' => $view->toViewData(),
            'statuses' => $project->statuses->map(fn (Status $status) => $status->only(['id', 'name', 'color', 'is_done'])),
            'tags' => $project->tags()->withCount('tasks')->get()->map->toTagData(),
            'customFields' => $customFields->map->toFieldData(),
            // Everything the workspace defines, for choosing what the project uses.
            'workspaceFields' => fn () => $user->can('update', $project)
                ? $current_team->customFields->map->toFieldData()
                : [],
            'canManageFields' => $user->can('update', $current_team),
            'tasks' => fn () => $tasks(false),
            'requests' => fn () => $tasks(true),
            // Every file in the project, for the Documents view only.
            'documentLabels' => fn () => $view->type !== ViewType::Documents ? [] :
                $project->documentLabels()->when($isClient, function ($labels) use ($project, $user, $current_team) {
                    $shared = $project->documents()->visibleTo($user, $current_team);
                    $labels->where(fn ($query) => $query
                        ->whereIn('id', (clone $shared)->select('category_id'))
                        ->orWhereIn('id', (clone $shared)->join('document_tags', 'document_tags.document_id', '=', 'project_documents.id')->select('tag_id')));
                })->orderBy('name')->get(['id', 'name', 'kind', 'color', 'icon']),
            'documents' => fn () => $view->type === ViewType::Documents
                ? (new ProjectFiles($project->setRelation('team', $current_team), $user, $isClient))->all()
                : [],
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
        ]);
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

    /**
     * Add a new view tab to the project.
     */
    public function store(Request $request, Team $current_team, Project $project): RedirectResponse
    {
        Gate::authorize('update', $project);

        // The Gantt type is only on offer once the module is switched on.
        $type = Rule::enum(ViewType::class);

        if (! $current_team->hasFeature(TeamFeature::Gantt)) {
            $type->except(ViewType::Gantt);
        }

        $validated = $request->validate([
            'type' => ['required', $type],
            'name' => ['nullable', 'string', 'max:100'],
        ]);

        $type = ViewType::from($validated['type']);

        $view = $project->views()->create([
            'name' => $validated['name'] ?? $type->label(),
            'type' => $type,
            'position' => (int) $project->views()->max('position') + 1,
        ]);

        return to_route('projects.views.show', [$current_team, $project, $view]);
    }

    /**
     * Rename a view or save its settings (grouping, sorting, columns, filters).
     */
    public function update(Request $request, Team $current_team, Project $project, ProjectView $view): RedirectResponse
    {
        Gate::authorize('update', $project);

        // Custom fields the project uses can be shown and sorted as columns too.
        $columns = [...self::COLUMNS, ...$project->customFields()->pluck('custom_fields.id')->map(fn (int $id) => "field_{$id}")];

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:100'],
            'settings' => ['sometimes', 'array'],
            'settings.library' => ['sometimes', Rule::prohibitedIf($view->type !== ViewType::Documents), 'array:category,tags,kind,source,expiry,sort,layout'],
            'settings.library.layout' => [Rule::in(['list', 'grid'])],
            'settings.library.category' => ['nullable', 'integer', 'min:0'],
            'settings.library.tags' => ['array', 'max:100'],
            'settings.library.tags.*' => ['integer', 'min:1', 'distinct'],
            'settings.library.kind' => [Rule::in(['any', 'image', 'pdf', 'word', 'sheet', 'slides', 'video', 'archive', 'other'])],
            'settings.library.source' => [Rule::in(['any', 'document', 'attachment', 'screenshot'])],
            'settings.library.expiry' => [Rule::in(['any', 'expired', '30', '60', '90', 'none', 'active'])],
            'settings.library.sort' => [Rule::in(['newest', 'oldest', 'name', 'size', 'expiry', 'category'])],
            'settings.show_closed' => ['sometimes', 'boolean'],
            'settings.zoom' => ['sometimes', Rule::in(['day', 'week', 'month'])],
            'settings.group_by' => ['sometimes', Rule::in([
                'status', 'priority', 'assignee',
                // A list is always grouped; a table doesn't have to be.
                ...($view->type === ViewType::Table ? ['none'] : []),
            ])],
            'settings.sort' => ['sometimes', 'array'],
            'settings.sort.column' => ['required_with:settings.sort', Rule::in(['position', 'title', ...$columns])],
            'settings.sort.direction' => ['required_with:settings.sort', Rule::in(['asc', 'desc'])],
            'settings.columns' => ['sometimes', 'array'],
            'settings.columns.*' => [Rule::in($columns)],
            // Filters are saved whole. In the id lists, 0 stands for "none":
            // unassigned tasks, or tasks without a priority. Ids aren't checked
            // against the project, as people and tags come and go; a filter
            // on something that no longer exists is ignored when shown.
            'settings.filters' => ['sometimes', 'array:assignees,priorities,tags,due'],
            'settings.filters.assignees' => ['sometimes', 'array', 'max:200'],
            'settings.filters.assignees.*' => ['integer', 'min:0', 'distinct'],
            'settings.filters.priorities' => ['sometimes', 'array', 'max:10'],
            'settings.filters.priorities.*' => ['integer', 'distinct', Rule::in([0, ...array_column(TaskPriority::cases(), 'value')])],
            'settings.filters.tags' => ['sometimes', 'array', 'max:200'],
            'settings.filters.tags.*' => ['integer', 'min:1', 'distinct'],
            'settings.filters.due' => ['sometimes', 'nullable', Rule::in(['overdue', 'today', 'week', 'none'])],
        ]);

        if (isset($validated['name'])) {
            $view->name = $validated['name'];
        }

        if (isset($validated['settings'])) {
            $view->settings = [...$view->settings, ...$validated['settings']];
        }

        $view->save();

        return back();
    }

    /**
     * Remove a view tab. A project always keeps at least one view.
     */
    public function destroy(Team $current_team, Project $project, ProjectView $view): RedirectResponse
    {
        Gate::authorize('update', $project);

        $next = $project->views->first(fn (ProjectView $other) => ! $other->is($view) && $other->availableFor($current_team));

        if (! $next) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('A project needs at least one view.')]);

            return back();
        }

        $view->delete();

        return to_route('projects.views.show', [$current_team, $project, $next]);
    }
}
