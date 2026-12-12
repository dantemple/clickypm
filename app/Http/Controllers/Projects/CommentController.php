<?php

namespace App\Http\Controllers\Projects;

use App\Actions\Tasks\CreateTask;
use App\Actions\Tasks\PostComment;
use App\Actions\Tasks\SendTaskNotifications;
use App\Actions\Tasks\SyncCommentMentions;
use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Task;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CommentController extends Controller
{
    /**
     * Add a comment, or an internal note when the author is on the team.
     */
    public function store(Request $request, Team $current_team, Project $project, Task $task, PostComment $postComment): RedirectResponse
    {
        Gate::authorize('view', $task);

        $validated = $request->validate([
            'body' => ['required_without:screenshots', 'nullable', 'string', 'max:10000'],
            'screenshots' => ['sometimes', 'array', 'min:1', 'max:5'],
            'screenshots.*' => ['required', 'file', 'mimetypes:'.implode(',', Attachment::PREVIEWABLE_TYPES), 'max:'.Attachment::MAX_KILOBYTES],
            'is_internal' => ['sometimes', 'boolean'],
        ]);

        $files = $request->file('screenshots', []);
        if (collect($files)->sum(fn ($file) => $file->getSize()) > Attachment::MAX_KILOBYTES * 1024) {
            throw ValidationException::withMessages(['screenshots' => __('Screenshots must total 10 MB or less.')]);
        }
        $disk = config('filesystems.attachments');
        $images = [];
        try {
            foreach ($files as $file) {
                $path = $file->store(Attachment::directoryFor($project->id, $task->id).'/comments', $disk);
                if (! $path) {
                    throw ValidationException::withMessages(['screenshots' => __('Could not save the screenshot. Please try again.')]);
                }
                $images[] = ['disk' => $disk, 'path' => $path, 'mime' => $file->getMimeType()];
            }
        } catch (\Throwable $error) {
            Storage::disk($disk)->delete(array_column($images, 'path'));
            throw $error;
        }

        $postComment->handle($request->user(), $task, $validated['body'] ?? __('Screenshot'), (bool) ($validated['is_internal'] ?? false), $images);

        return back();
    }

    public function screenshot(Request $request, Team $current_team, Project $project, Task $task, Comment $comment, int $index): StreamedResponse
    {
        Gate::authorize('view', $task);
        abort_if($comment->is_internal && $request->user()->isClientOf($current_team), 403);
        $image = $comment->screenshots[$index] ?? null;
        abort_if($image === null, 404);

        return Storage::disk($image['disk'])->response($image['path'], null, [
            'Content-Type' => $image['mime'],
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function createTask(Request $request, Team $current_team, Project $project, Task $task, Comment $comment, CreateTask $create): RedirectResponse
    {
        Gate::authorize('update', $project);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:20000'],
            'assignee_id' => ['nullable', 'integer', Rule::exists('team_members', 'user_id')->where('team_id', $current_team->id)],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $create->handle($request->user(), $project, [...$data, 'source_comment_id' => $comment->id]);
        $task->touch();
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Task created and linked to the comment.')]);

        return back();
    }

    /**
     * Change the wording of one of your own comments. Anyone the edit newly
     * mentions hears about it; everyone else already has.
     */
    public function update(Request $request, Team $current_team, Project $project, Task $task, Comment $comment, SyncCommentMentions $mentions, SendTaskNotifications $notifications): RedirectResponse
    {
        Gate::authorize('view', $task);

        abort_unless($comment->user_id === $request->user()->id, 403);

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:10000'],
        ]);

        if ($validated['body'] !== $comment->body) {
            $comment->update(['body' => $validated['body'], 'edited_at' => now()]);

            $notifications->commentMentioned($comment, $mentions->handle($comment));
        }

        return back();
    }

    /**
     * Delete one of your own comments.
     */
    public function destroy(Request $request, Team $current_team, Project $project, Task $task, Comment $comment): RedirectResponse
    {
        Gate::authorize('view', $task);

        abort_unless($comment->user_id === $request->user()->id, 403);

        $comment->delete();

        return back();
    }
}
