<?php

namespace App\Http\Controllers\Projects;

use App\Actions\Tasks\BulkUpdateTasks;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tasks\BulkTaskRequest;
use App\Models\Project;
use App\Models\Task;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Acts on several of a project's tasks at once. Ids that aren't (or are no
 * longer) the project's are skipped, so a teammate deleting one of the
 * ticked tasks doesn't stop the rest from changing.
 */
class BulkTaskController extends Controller
{
    /**
     * Set the same status, priority or assignee on the tasks.
     */
    public function update(BulkTaskRequest $request, Team $current_team, Project $project, BulkUpdateTasks $updateTasks): RedirectResponse
    {
        Gate::authorize('update', $project);

        $updateTasks->handle(
            $request->user(),
            $project,
            $request->validated('ids'),
            $request->safe()->except('ids'),
        );

        return back();
    }

    /**
     * Move the tasks to the trash.
     */
    public function destroy(BulkTaskRequest $request, Team $current_team, Project $project): RedirectResponse
    {
        Gate::authorize('update', $project);

        DB::transaction(fn () => $project->tasks()
            ->where('needs_triage', false)
            ->whereKey($request->validated('ids'))
            ->get()
            ->each(fn (Task $task) => $task->moveToTrash($request->user())));

        return back();
    }

    /**
     * Bring the tasks back from the trash (the toast's Undo).
     */
    public function restore(BulkTaskRequest $request, Team $current_team, Project $project): RedirectResponse
    {
        Gate::authorize('update', $project);

        DB::transaction(fn () => Task::onlyTrashed()
            ->where('project_id', $project->id)
            ->whereKey($request->validated('ids'))
            ->get()
            ->each(fn (Task $task) => $task->restore()));

        return back();
    }
}
