<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\ProjectDocument;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentLinkController extends Controller
{
    public function store(Request $request, Team $current_team, Project $project, ProjectDocument $document): RedirectResponse
    {
        Gate::authorize('update', $project);
        abort_if($project->archived_at !== null || $document->restricted || $document->archived_at !== null, 403);
        $hours = $request->validate(['hours' => ['required', 'integer', Rule::in([1, 24, 168, 720])]])['hours'];
        $document->forceFill(['link_id' => (string) Str::uuid(), 'link_expires_at' => now()->addHours((int) $hours)])->save();

        $document->record('Created external link for '.$hours.' hours');

        return back();
    }

    public function destroy(Team $current_team, Project $project, ProjectDocument $document): RedirectResponse
    {
        Gate::authorize('update', $project);
        abort_if($document->restricted || $document->archived_at !== null, 403);
        $document->record('Revoked external link');
        $document->forceFill(['link_id' => null, 'link_expires_at' => null])->save();

        return back();
    }

    // No workspace login required. Stream from the private disk so a separate
    // storage URL cannot outlive a revoked or expired link.
    public function download(Request $request, string $link): StreamedResponse
    {
        abort_unless($request->hasValidSignature(), 404);
        $document = ProjectDocument::where('link_id', $link)
            ->where('restricted', false)->whereNull('archived_at')
            ->where('link_expires_at', '>', now())
            ->whereHas('project', fn ($query) => $query->active()->whereHas('team'))
            ->firstOrFail();

        return Storage::disk($document->disk)->download($document->path, $document->name, [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
