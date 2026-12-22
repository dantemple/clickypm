<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Project;
use App\Models\ProjectDocument;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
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

        $data = $request->validate([
            ...$this->classificationRules($project),
            'restricted' => ['sometimes', 'boolean'],
            'files' => ['required', 'array', 'max:10'],
            'files.*' => ['file', 'max:'.Attachment::MAX_KILOBYTES],
        ]);

        foreach ($request->file('files') as $file) {
            $document = ProjectDocument::store($project, $file, $request->user(), $request->boolean('restricted'));
            if (isset($data['category_id'])) {
                $document->category_id = $data['category_id'];
            }
            if (! empty($data['tag_ids'])) {
                $document->tags()->sync($data['tag_ids']);
            }
            $document->save();
        }

        return back();
    }

    /** @return array<string,array<int,mixed>> */
    private function classificationRules(Project $project): array
    {
        $label = fn (string $kind) => Rule::exists('document_labels', 'id')->where('project_id', $project->id)->where('kind', $kind);

        return [
            'category_id' => ['nullable', 'integer', $label('category')],
            'tag_ids' => ['array', 'max:100'],
            'tag_ids.*' => ['integer', 'distinct', $label('tag')],
        ];
    }

    /** Apply only the fields selected in the editor, including explicit clears. */
    public function bulk(Request $request, Team $current_team, Project $project): RedirectResponse
    {
        Gate::authorize('update', $project);
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer', 'distinct'],
            'notes' => [Rule::prohibitedIf(count($request->array('ids')) !== 1), 'nullable', 'string', 'max:5000'],
            'renewal_mode' => ['sometimes', 'required', Rule::in(['email', 'task', 'both'])],
            'display_name' => [Rule::prohibitedIf(count($request->array('ids')) !== 1), 'nullable', 'string', 'max:255'],
            ...$this->classificationRules($project),
            'tag_mode' => ['required_with:tag_ids', Rule::in(['add', 'remove', 'replace'])],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'remind_days' => ['required_with:remind_user_id', 'nullable', 'integer', Rule::in([1, 7, 14, 30, 60, 90])],
            'remind_user_id' => ['required_with:remind_days', 'nullable', 'integer', Rule::exists('team_members', 'user_id')->where('team_id', $current_team->id)->whereNot('role', 'client')],
        ]);

        DB::transaction(function () use ($data, $project, $current_team, $request) {
            $documents = $project->documents()->visibleTo($request->user(), $current_team)->whereNull('archived_at')->whereKey($data['ids'])->orderBy('id')->lockForUpdate()->get();
            abort_unless($documents->count() === count($data['ids']), 404);
            foreach ($documents as $document) {
                if ($document->restricted && isset($data['remind_user_id']) && ! $document->allowedMembers()->whereKey($data['remind_user_id'])->exists() && $current_team->owner()?->getKey() !== (int) $data['remind_user_id']) {
                    throw ValidationException::withMessages(['remind_user_id' => 'Choose a team member with access to every selected document.']);
                }
                $document->fill(array_intersect_key($data, array_flip(['category_id', 'display_name', 'expires_on', 'notes', 'renewal_mode'])));
                if (array_key_exists('remind_days', $data) || array_key_exists('remind_user_id', $data)) {
                    $document->remind_days = $data['remind_days'] ?? null;
                    $document->remind_user_id = $data['remind_user_id'] ?? null;
                }
                if (! $document->expires_on) {
                    if (isset($data['remind_days'])) {
                        throw ValidationException::withMessages(['expires_on' => 'Set an expiry date before adding a reminder.']);
                    }
                    $document->remind_days = $document->remind_user_id = null;
                }
                if (! $document->remind_days) {
                    $document->renewal_mode = 'email';
                }
                if ($document->isDirty(['expires_on', 'remind_days', 'remind_user_id'])) {
                    $document->reminded_at = null;
                }
                $changes = [];
                foreach (['name' => ['display_name'], 'notes' => ['notes'], 'category' => ['category_id'], 'expiry' => ['expires_on'], 'renewal' => ['remind_days', 'remind_user_id', 'renewal_mode']] as $field => $columns) {
                    if ($document->isDirty($columns)) {
                        $changes[] = $field;
                    }
                }
                if (isset($data['tag_ids'])) {
                    $before = $document->tags()->pluck('document_labels.id')->sort()->values()->all();
                    match ($data['tag_mode'] ?? 'replace') {
                        'add' => $document->tags()->syncWithoutDetaching($data['tag_ids']),
                        'remove' => $document->tags()->detach($data['tag_ids']),
                        default => $document->tags()->sync($data['tag_ids']),
                    };
                    if ($before !== $document->tags()->pluck('document_labels.id')->sort()->values()->all()) {
                        $changes[] = 'tags';
                    }
                }
                if ($changes) {
                    $document->record('Updated '.implode(', ', $changes));
                }
                $document->save();
            }
        });

        return back();
    }

    /**
     * Share a document with the project's clients, or stop sharing it.
     */
    public function update(Request $request, Team $current_team, Project $project, ProjectDocument $document): RedirectResponse
    {
        Gate::authorize('update', $project);

        abort_if($document->restricted || $document->archived_at !== null, 403);
        $document->update($request->validate([
            'shared_with_clients' => ['required', 'boolean'],
        ]));
        if ($document->wasChanged('shared_with_clients')) {
            $document->record($document->shared_with_clients ? 'Shared with clients' : 'Stopped sharing with clients');
        }

        return back();
    }

    public function download(Request $request, Team $current_team, Project $project, ProjectDocument $document): StreamedResponse|RedirectResponse
    {
        $this->authorizeOpening($request, $current_team, $project, $document);

        return $request->boolean('pdf') ? $document->pdfResponse() : $document->downloadResponse();
    }

    /**
     * Show an image inline, for thumbnails.
     */
    public function preview(Request $request, Team $current_team, Project $project, ProjectDocument $document): StreamedResponse|RedirectResponse
    {
        $this->authorizeOpening($request, $current_team, $project, $document);

        return $document->previewResponse();
    }

    public function destroy(Request $request, Team $current_team, Project $project, ProjectDocument $document): RedirectResponse
    {
        Gate::authorize('update', $project);

        abort_unless($document->mayRead($request->user(), $current_team), 403);
        DB::transaction(function () use ($document, $request) {
            $document->stopSharing();
            $document->record('Moved to trash');
            $document->moveToTrash($request->user());
        });

        return back();
    }

    private function authorizeOpening(Request $request, Team $team, Project $project, ProjectDocument $document): void
    {
        Gate::authorize('view', $project);

        abort_unless($document->mayRead($request->user(), $team), 403);
    }
}
