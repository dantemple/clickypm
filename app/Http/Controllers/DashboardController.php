<?php

namespace App\Http\Controllers;

use App\Enums\TeamFeature;
use App\Models\Attachment;
use App\Models\Project;
use App\Models\Subtask;
use App\Models\Task;
use App\Models\TeamInvitation;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $email = strtolower($request->user()->email);

        $pendingInvitations = TeamInvitation::query()
            ->with(['inviter', 'team'])
            ->whereRaw('LOWER(email) = ?', [$email])
            ->whereNull('accepted_at')
            ->where(fn ($query) => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>=', now()))
            ->latest()
            ->get()
            ->map(fn (TeamInvitation $invitation) => [
                'code' => $invitation->code,
                'inviterName' => $invitation->inviter->name,
                'team' => [
                    'name' => $invitation->team->name,
                    'slug' => $invitation->team->slug,
                ],
            ]);

        $team = $request->user()->currentTeam;
        $isClient = $request->user()->isClientOf($team);

        $projects = $team->projects()
            ->active()
            ->visibleTo($isClient)
            ->withCount([
                'tasks' => fn ($query) => $query->where('needs_triage', false),
                'tasks as done_tasks_count' => fn ($query) => $query->where('needs_triage', false)->whereNotNull('completed_at'),
                'tasks as requests_count' => fn ($query) => $query->pendingRequests()->visibleTo($request->user(), $isClient),
            ])
            ->get()
            ->map(fn (Project $project) => [
                'id' => $project->id,
                'name' => $project->name,
                'key' => $project->key,
                'color' => $project->color,
                'description' => $project->description,
                'tasksCount' => $project->tasks_count,
                'doneTasksCount' => $project->done_tasks_count,
                'requestsCount' => $project->requests_count,
            ]);

        if ($isClient) {
            $id = $request->user()->id;
            $approvals = $team->hasFeature(TeamFeature::Approvals);
            $visible = Task::query()
                ->select(['id', 'title', 'project_id', 'status_id', 'needs_triage', 'declined_at', 'created_by', 'assignee_id', 'due_date', 'completed_at'])
                ->when($approvals, fn ($query) => $query->addSelect('approval'))
                ->whereIn('project_id', $projects->pluck('id'))
                ->visibleTo($request->user(), true)->with('status:id,name');
            $personal = (clone $visible)->where(function ($query) use ($id, $approvals) {
                $query->where('created_by', $id)
                    ->orWhere(fn ($query) => $query->where('assignee_id', $id)->whereNull('completed_at')->where('needs_triage', false))
                    ->when($approvals, fn ($query) => $query->orWhere(fn ($query) => $query
                        ->where('approval->state', 'pending')->where('approval->reviewer_id', $id)));
            })->latest('updated_at')->get();
            $delivered = $visible->where('needs_triage', false)->whereNotNull('completed_at')
                ->latest('completed_at')->limit(5)->get();

            return Inertia::render('dashboard', [
                'pendingInvitations' => $pendingInvitations,
                'projectStats' => $projects,
                'maxUploadMegabytes' => Attachment::MAX_KILOBYTES / 1024,
                'clientWork' => $personal->merge($delivered)->values()->map(function (Task $task) use ($id, $approvals) {
                    $review = $approvals && ($task->approval['state'] ?? null) === 'pending' && $task->approval['reviewer_id'] === $id;
                    $assigned = ! $task->needs_triage && ! $task->completed_at && $task->assignee_id === $id;

                    return [
                        ...$task->only(['id', 'project_id', 'title']),
                        'group' => $review || $assigned ? 'attention' : ($task->created_by === $id ? 'requests' : 'delivered'),
                        'label' => match (true) {
                            $review => __('Review requested'),
                            $assigned => __('Assigned to you'),
                            (bool) $task->declined_at => __('Declined'),
                            $task->needs_triage => __('Awaiting review'),
                            default => $task->status->name,
                        },
                        'due' => $assigned ? $task->due_date?->toDateString() : null,
                    ];
                }),
            ]);
        }

        $assigned = Task::query()
            ->with(['project:id,name,key,color', 'status:id,name,color,is_done', 'creator:id,name', 'tags'])
            ->whereHas('project', fn ($query) => $query->where('team_id', $team->id)->active()->visibleTo($isClient))
            ->where('assignee_id', $request->user()->id)
            ->where('needs_triage', false)
            ->whereNull('completed_at');

        // Include adjacent dates so the browser can use its own local day.
        $today = today('UTC');
        $dates = [$today->copy()->subDay()->toDateString(), $today->toDateString(), $today->copy()->addDay()->toDateString()];
        $dueCounts = (clone $assigned)
            ->whereDate('due_date', '>=', $dates[0])
            ->whereDate('due_date', '<=', $dates[2])
            ->selectRaw('DATE(due_date) as due_day, count(*) as total')
            ->groupByRaw('DATE(due_date)')
            ->toBase()->pluck('total', 'due_day');

        $due = $request->query('due');
        $due = in_array($due, $dates, true) ? $due : null;
        $total = (clone $assigned)->count();
        $subtaskCount = Subtask::openAssignments()->where('assignee_id', $request->user()->id)
            ->whereHas('task', fn ($query) => $query->whereIn('project_id', $projects->pluck('id')))->count();
        $perPage = 50;
        $lastPage = max(1, (int) ceil(($due ? $dueCounts->get($due, 0) : $total) / $perPage));
        $page = min($lastPage, max(1, $request->integer('page', 1)));

        $myTasks = $assigned
            ->when($due, fn ($query) => $query->whereDate('due_date', $due))
            ->orderByRaw('due_date IS NULL, due_date')
            ->orderBy('id')
            ->forPage($page, $perPage)
            ->get()
            ->map(fn (Task $task) => [
                ...$task->toTaskData(),
                'project' => $task->project->only(['id', 'name', 'key', 'color']),
                'status' => $task->status->only(['id', 'name', 'color', 'is_done']),
            ]);

        return Inertia::render('dashboard', [
            'pendingInvitations' => $pendingInvitations,
            'projectStats' => $projects,
            'myTasks' => $myTasks,
            'myTaskStats' => compact('total', 'subtaskCount', 'dueCounts', 'due', 'page', 'lastPage'),
        ]);
    }
}
