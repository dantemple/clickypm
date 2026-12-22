<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\DocumentLabel;
use App\Models\Project;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class DocumentLabelController extends Controller
{
    public function store(Request $request, Team $current_team, Project $project): RedirectResponse
    {
        Gate::authorize('update', $project);
        $kind = $request->validate(['kind' => ['required', Rule::in(['category', 'tag'])]])['kind'];
        $project->documentLabels()->create(['kind' => $kind, ...$this->fields($request, $project, $kind)]);

        return back();
    }

    public function update(Request $request, Team $current_team, Project $project, DocumentLabel $documentLabel): RedirectResponse
    {
        Gate::authorize('update', $project);
        $documentLabel->update($this->fields($request, $project, $documentLabel->kind, $documentLabel));

        return back();
    }

    public function destroy(Team $current_team, Project $project, DocumentLabel $documentLabel): RedirectResponse
    {
        Gate::authorize('update', $project);
        $documentLabel->delete();

        return back();
    }

    /** @return array<string,mixed> */
    private function fields(Request $request, Project $project, string $kind, ?DocumentLabel $label = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique('document_labels')->where('project_id', $project->id)->where('kind', $kind)->ignore($label?->id)],
            'color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'icon' => ['nullable', Rule::in(['folder', 'shield', 'contract', 'finance', 'certificate', 'people', 'image', 'briefcase'])],
        ]);
    }
}
