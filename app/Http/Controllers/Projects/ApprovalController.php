<?php

namespace App\Http\Controllers\Projects;

use App\Actions\Tasks\SendTaskNotifications;
use App\Enums\TeamFeature;
use App\Enums\TeamRole;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Task;
use App\Models\Team;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ApprovalController extends Controller
{
    public function store(Request $request, Team $current_team, Project $project, Task $task, SendTaskNotifications $notifications): RedirectResponse
    {
        Gate::authorize('update', $project);
        abort_unless($current_team->hasFeature(TeamFeature::Approvals) && ! $project->hidden_from_clients, 404);
        $data = $request->validate(['reviewer_id' => ['required', 'integer']]);
        $client = $current_team->members()->wherePivot('role', TeamRole::Client->value)->whereKey($data['reviewer_id'])->first();
        if (! $client) {
            throw ValidationException::withMessages(['reviewer_id' => __('Choose a client in this workspace.')]);
        }

        $review = DB::transaction(function () use ($task, $client, $request) {
            $review = Task::lockForUpdate()->findOrFail($task->id);
            abort_if($review->needs_triage, 422);
            if (($review->approval['state'] ?? null) === 'pending') {
                throw ValidationException::withMessages(['reviewer_id' => __('Cancel the current request before asking again.')]);
            }

            $review->approval = [
                'id' => (string) Str::uuid(),
                'state' => 'pending',
                'reviewer_id' => $client->id,
                'requested_by' => $request->user()->id,
                'requested_at' => now()->toIso8601String(),
            ];
            $review->save();
            $review->recordActivity('approval_requested', ['name' => $client->name, 'revision' => $review->approval['id']]);

            return $review;
        });

        $notifications->approvalChanged($review, $request->user(), $client);

        return back();
    }

    public function update(Request $request, Team $current_team, Project $project, Task $task, SendTaskNotifications $notifications): RedirectResponse
    {
        Gate::authorize('view', $task);
        abort_unless($current_team->hasFeature(TeamFeature::Approvals), 404);
        $data = $request->validate([
            'id' => ['required', 'uuid'],
            'state' => ['required', Rule::in(['approved', 'changes', 'cancelled'])],
            'reason' => ['required_if:state,changes', 'nullable', 'string', 'max:2000'],
        ]);
        $actor = $request->user();
        $cancel = $data['state'] === 'cancelled';
        abort_unless($cancel ? $actor->can('update', $project) : $actor->isClientOf($current_team), 403);

        $review = DB::transaction(function () use ($task, $data, $actor, $cancel) {
            $review = Task::lockForUpdate()->findOrFail($task->id);
            $approval = $review->approval;
            if (! $approval || $approval['id'] !== $data['id'] || $approval['state'] !== 'pending') {
                throw ValidationException::withMessages(['id' => __('This review is no longer current. Refresh the task.')]);
            }
            abort_unless($cancel || $approval['reviewer_id'] === $actor->id, 403);

            $reason = $data['state'] === 'changes' ? $data['reason'] : null;
            $review->approval = $cancel ? null : [
                ...$approval, 'state' => $data['state'], 'reason' => $reason, 'decided_at' => now()->toIso8601String(),
            ];
            $review->save();
            if (! $cancel) {
                $review->recordActivity('approval_'.$data['state'], ['revision' => $approval['id'], 'reason' => $reason]);
            }

            return $review;
        });

        if ($review->approval && ($requester = User::whereKey($review->approval['requested_by'])->first())) {
            $notifications->approvalChanged($review, $actor, $requester);
        }

        return back();
    }
}
