<?php

namespace App\Http\Controllers\Projects;

use App\Actions\Tasks\UpdateTask;
use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\DocumentVersion;
use App\Models\Project;
use App\Models\ProjectDocument;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class DocumentLifecycleController extends Controller
{
    public function replace(Request $request, Team $current_team, Project $project, ProjectDocument $document, UpdateTask $update): RedirectResponse
    {
        Gate::authorize('update', $project);
        $actor = $request->user();
        abort_unless($document->mayRead($actor, $current_team) && ! $document->archived_at, 403);
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.Attachment::MAX_KILOBYTES],
            'version' => ['required', 'integer', 'min:1'],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'complete_task_id' => ['nullable', 'integer'],
        ]);
        $file = ProjectDocument::fileAttributes($project, $data['file'], $actor);
        try {
            DB::transaction(function () use ($current_team, $project, $document, $actor, $data, $file, $update) {
                $doc = $project->documents()->lockForUpdate()->findOrFail($document->id);
                abort_unless($doc->mayRead($actor, $current_team) && ! $doc->archived_at, 403);
                if ((int) $data['version'] !== $doc->version) {
                    throw ValidationException::withMessages(['file' => 'A newer version was uploaded. Refresh before replacing it.']);
                }
                if (isset($data['complete_task_id'])) {
                    $task = $doc->renewalTasks()->where('tasks.project_id', $project->id)
                        ->wherePivot('expires_on', $doc->expires_on?->toDateString())->whereNull('completed_at')
                        ->whereKey($data['complete_task_id'])->first();
                    $done = $project->statuses()->where('is_done', true)->first();
                    if (! $task || ! $done) {
                        throw ValidationException::withMessages(['complete_task_id' => 'The renewal task or completion status is unavailable.']);
                    }
                    $update->handle($actor, $task, ['status_id' => $done->id]);
                    $doc->record('Completed renewal task', $actor);
                }
                $doc->versions()->create([
                    ...$doc->only(['version', 'disk', 'path', 'name', 'mime_type', 'size', 'user_id', 'expires_on']),
                    'uploaded_at' => $doc->version_uploaded_at ?? $doc->created_at,
                ]);
                $doc->forceFill([...$file, 'version' => $doc->version + 1, 'version_uploaded_at' => now(), 'link_id' => null, 'link_expires_at' => null]);
                if (array_key_exists('expires_on', $data)) {
                    $doc->expires_on = $data['expires_on'];
                    if ($doc->isDirty('expires_on')) {
                        $doc->reminded_at = null;
                    }
                    if (! $doc->expires_on) {
                        $doc->remind_days = $doc->remind_user_id = null;
                        $doc->renewal_mode = 'email';
                    }
                }
                $doc->save();
                $doc->record('Uploaded version '.$doc->version, $actor);
            });
        } catch (Throwable $e) {
            Storage::disk($file['disk'])->delete($file['path']);
            throw $e;
        }

        return back();
    }

    public function download(Request $request, Team $current_team, Project $project, ProjectDocument $document, DocumentVersion $version): StreamedResponse
    {
        Gate::authorize('update', $project);
        abort_unless($document->mayRead($request->user(), $current_team), 403);

        return Storage::disk($version->disk)->download($version->path, $version->name, [
            'Content-Type' => 'application/octet-stream', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function access(Request $request, Team $current_team, Project $project, ProjectDocument $document): RedirectResponse
    {
        Gate::authorize('update', $project);
        $actor = $request->user();
        $data = $request->validate([
            'restricted' => ['required', 'boolean'],
            'members' => ['array', 'max:500'],
            'members.*' => ['integer', 'distinct', Rule::exists('team_members', 'user_id')->where('team_id', $current_team->id)->whereNot('role', 'client')],
        ]);
        DB::transaction(function () use ($actor, $project, $current_team, $document, $data) {
            $doc = $project->documents()->lockForUpdate()->findOrFail($document->id);
            abort_unless($doc->mayRead($actor, $current_team) && $doc->mayManageAccess($actor, $current_team) && ! $doc->archived_at, 403);
            $doc->restricted = (bool) $data['restricted'];
            $doc->restricted_by = $doc->restricted ? $actor->id : null;
            $ids = $doc->restricted ? array_unique([...($data['members'] ?? []), $actor->id]) : [];
            $doc->allowedMembers()->sync($ids);
            if ($doc->restricted) {
                $doc->stopSharing();
                if ($doc->remind_user_id && ! in_array($doc->remind_user_id, $ids) && $doc->remind_user_id !== $current_team->owner()?->getKey()) {
                    $doc->remind_user_id = $doc->remind_days = $doc->reminded_at = null;
                    $doc->renewal_mode = 'email';
                    $doc->record('Disabled renewal for removed member', $actor);
                }
            }
            $doc->save();
            $doc->record($doc->restricted ? 'Updated restricted access' : 'Opened access to the team', $actor);
        });

        return back();
    }

    public function archive(Request $request, Team $current_team, Project $project, ProjectDocument $document): RedirectResponse
    {
        Gate::authorize('update', $project);
        abort_unless($document->mayRead($request->user(), $current_team), 403);
        $archive = $request->validate(['archived' => ['required', 'boolean']])['archived'];
        if ($archive) {
            $document->stopSharing();
        }
        $document->archived_at = $archive ? now() : null;
        $document->save();
        $document->record($archive ? 'Archived document' : 'Unarchived document');

        return back();
    }
}
