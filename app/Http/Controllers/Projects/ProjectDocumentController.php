<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Project;
use App\Models\ProjectDocument;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Files kept with the project itself. The team manages them; clients can
 * only open the ones that have been shared with them.
 */
class ProjectDocumentController extends Controller
{
    public function store(Request $request, Team $current_team, Project $project): RedirectResponse
    {
        Gate::authorize('update', $project);

        $request->validate([
            'files' => ['required', 'array', 'max:10'],
            'files.*' => ['file', 'max:'.Attachment::MAX_KILOBYTES],
        ]);

        foreach ($request->file('files') as $file) {
            ProjectDocument::store($project, $file, $request->user());
        }

        return back();
    }

    /**
     * Share a document with the project's clients, or stop sharing it.
     */
    public function update(Request $request, Team $current_team, Project $project, ProjectDocument $document): RedirectResponse
    {
        Gate::authorize('update', $project);

        $document->update($request->validate([
            'shared_with_clients' => ['required', 'boolean'],
        ]));

        return back();
    }

    public function download(Request $request, Team $current_team, Project $project, ProjectDocument $document): StreamedResponse|RedirectResponse
    {
        $this->authorizeOpening($request, $current_team, $project, $document);

        return $document->downloadResponse();
    }

    /**
     * Show an image inline, for thumbnails.
     */
    public function preview(Request $request, Team $current_team, Project $project, ProjectDocument $document): StreamedResponse|RedirectResponse
    {
        $this->authorizeOpening($request, $current_team, $project, $document);

        return $document->previewResponse();
    }

    public function destroy(Team $current_team, Project $project, ProjectDocument $document): RedirectResponse
    {
        Gate::authorize('update', $project);

        $document->delete();

        return back();
    }

    private function authorizeOpening(Request $request, Team $team, Project $project, ProjectDocument $document): void
    {
        Gate::authorize('view', $project);

        abort_if(! $document->shared_with_clients && $request->user()->isClientOf($team), 403);
    }
}
