<?php

use App\Http\Controllers\ActivityController;
use App\Http\Controllers\AskController;
use App\Http\Controllers\AvatarController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\GitHubWebhookController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\MyWorkController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\Projects\ApprovalController;
use App\Http\Controllers\Projects\ArchivedProjectController;
use App\Http\Controllers\Projects\AttachmentController;
use App\Http\Controllers\Projects\BulkTaskController;
use App\Http\Controllers\Projects\CommentController;
use App\Http\Controllers\Projects\DependencyController;
use App\Http\Controllers\Projects\DocumentLabelController;
use App\Http\Controllers\Projects\DocumentLifecycleController;
use App\Http\Controllers\Projects\DocumentLinkController;
use App\Http\Controllers\Projects\ProjectController;
use App\Http\Controllers\Projects\ProjectCustomFieldController;
use App\Http\Controllers\Projects\ProjectDocumentController;
use App\Http\Controllers\Projects\ProjectGitHubController;
use App\Http\Controllers\Projects\ProjectStatusController;
use App\Http\Controllers\Projects\ProjectTagController;
use App\Http\Controllers\Projects\ProjectViewController;
use App\Http\Controllers\Projects\SubtaskController;
use App\Http\Controllers\Projects\TaskController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\Teams\TeamGitHubController;
use App\Http\Controllers\Teams\TeamInvitationController;
use App\Http\Controllers\TimelineController;
use App\Http\Controllers\TrashController;
use App\Http\Middleware\EnsureTeamMembership;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');

Route::get('shared/documents/{link}', [DocumentLinkController::class, 'download'])
    ->whereUuid('link')->middleware('throttle:60,1')->name('shared.documents.download');

Route::get('avatars/{user}/{file}', [AvatarController::class, 'show'])->middleware('auth')->name('avatars.show');

Route::prefix('{current_team}')
    ->middleware(['auth', 'verified', EnsureTeamMembership::class])
    ->scopeBindings()
    ->group(function () {
        Route::get('dashboard', DashboardController::class)->name('dashboard');
        Route::get('my-work', MyWorkController::class)->name('myWork');
        Route::get('search', SearchController::class)->middleware('throttle:60,1')->name('search');
        Route::get('activity', ActivityController::class)->name('activity');
        Route::get('timeline', TimelineController::class)->name('timeline');
        Route::get('ask', [AskController::class, 'show'])->name('ask');
        Route::post('ask', [AskController::class, 'answer'])->middleware('throttle:20,1')->name('ask.answer');
        Route::get('ask/{chat}', [AskController::class, 'show'])->whereNumber('chat')->name('ask.chats.show');
        Route::delete('ask/{chat}', [AskController::class, 'destroy'])->whereNumber('chat')->name('ask.chats.destroy');
        Route::post('ask/actions/{action}/confirm', [AskController::class, 'confirm'])->whereNumber('action')->middleware('throttle:60,1')->name('ask.actions.confirm');
        Route::post('ask/actions/{action}/dismiss', [AskController::class, 'dismiss'])->whereNumber('action')->middleware('throttle:60,1')->name('ask.actions.dismiss');

        // Under "inbox" rather than "notifications" so the path can't shadow settings/notifications.
        Route::get('inbox', [NotificationController::class, 'index'])->name('notifications.index');
        Route::post('inbox/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
        Route::patch('inbox/{notification}', [NotificationController::class, 'read'])->name('notifications.read');

        Route::post('projects', [ProjectController::class, 'store'])->name('projects.store');
        Route::get('projects/{project}', [ProjectController::class, 'show'])->name('projects.show');
        Route::patch('projects/{project}', [ProjectController::class, 'update'])->name('projects.update');
        Route::delete('projects/{project}', [ProjectController::class, 'destroy'])->name('projects.destroy');
        Route::post('projects/{project}/duplicate', [ProjectController::class, 'duplicate'])->name('projects.duplicate');
        Route::post('projects/{project}/archive', [ProjectController::class, 'archive'])->name('projects.archive');
        Route::post('projects/{project}/unarchive', [ProjectController::class, 'unarchive'])->name('projects.unarchive');
        Route::post('projects/{project}/move', [ProjectController::class, 'move'])->name('projects.move');
        Route::get('archived', [ArchivedProjectController::class, 'index'])->name('archived');

        Route::put('projects/{project}/statuses', [ProjectStatusController::class, 'update'])->name('projects.statuses.update');
        Route::put('projects/{project}/custom-fields', [ProjectCustomFieldController::class, 'update'])->name('projects.fields.update');
        Route::put('projects/{project}/tags', [ProjectTagController::class, 'update'])->name('projects.tags.update');
        Route::put('projects/{project}/github', [ProjectGitHubController::class, 'update'])->name('projects.github.update');

        Route::post('projects/{project}/views', [ProjectViewController::class, 'store'])->name('projects.views.store');
        Route::get('projects/{project}/views/{view}', [ProjectViewController::class, 'show'])->name('projects.views.show');
        Route::patch('projects/{project}/views/{view}', [ProjectViewController::class, 'update'])->name('projects.views.update');
        Route::delete('projects/{project}/views/{view}', [ProjectViewController::class, 'destroy'])->name('projects.views.destroy');

        Route::post('projects/{project}/document-labels', [DocumentLabelController::class, 'store'])->name('projects.document-labels.store');
        Route::patch('projects/{project}/document-labels/{documentLabel}', [DocumentLabelController::class, 'update'])->name('projects.document-labels.update');
        Route::delete('projects/{project}/document-labels/{documentLabel}', [DocumentLabelController::class, 'destroy'])->name('projects.document-labels.destroy');
        Route::patch('projects/{project}/documents', [ProjectDocumentController::class, 'bulk'])->name('projects.documents.bulk');
        Route::post('projects/{project}/documents/{document}/link', [DocumentLinkController::class, 'store'])->middleware('throttle:30,1')->name('projects.documents.link.store');
        Route::delete('projects/{project}/documents/{document}/link', [DocumentLinkController::class, 'destroy'])->name('projects.documents.link.destroy');
        Route::post('projects/{project}/documents/{document}/versions', [DocumentLifecycleController::class, 'replace'])->name('projects.documents.versions.store');
        Route::get('projects/{project}/documents/{document}/versions/{version}', [DocumentLifecycleController::class, 'download'])->name('projects.documents.versions.download');
        Route::patch('projects/{project}/documents/{document}/access', [DocumentLifecycleController::class, 'access'])->name('projects.documents.access');
        Route::patch('projects/{project}/documents/{document}/archive', [DocumentLifecycleController::class, 'archive'])->name('projects.documents.archive');
        Route::post('projects/{project}/documents', [ProjectDocumentController::class, 'store'])->name('projects.documents.store');
        Route::get('projects/{project}/documents/{document}', [ProjectDocumentController::class, 'download'])->name('projects.documents.download');
        Route::get('projects/{project}/documents/{document}/preview', [ProjectDocumentController::class, 'preview'])->name('projects.documents.preview');
        Route::patch('projects/{project}/documents/{document}', [ProjectDocumentController::class, 'update'])->name('projects.documents.update');
        Route::delete('projects/{project}/documents/{document}', [ProjectDocumentController::class, 'destroy'])->name('projects.documents.destroy');

        Route::post('projects/{project}/tasks', [TaskController::class, 'store'])->name('projects.tasks.store');
        // Several tasks at once, listed by id in the request.
        Route::patch('projects/{project}/tasks', [BulkTaskController::class, 'update'])->name('projects.tasks.bulk.update');
        Route::delete('projects/{project}/tasks', [BulkTaskController::class, 'destroy'])->name('projects.tasks.bulk.destroy');
        Route::post('projects/{project}/tasks/restore', [BulkTaskController::class, 'restore'])->name('projects.tasks.bulk.restore');
        Route::patch('projects/{project}/tasks/{task}', [TaskController::class, 'update'])->name('projects.tasks.update');
        Route::delete('projects/{project}/tasks/{task}', [TaskController::class, 'destroy'])->name('projects.tasks.destroy');
        Route::post('projects/{project}/tasks/{task}/duplicate', [TaskController::class, 'duplicate'])->name('projects.tasks.duplicate');
        Route::post('projects/{project}/tasks/{task}/approval', [ApprovalController::class, 'store'])->name('projects.tasks.approval.store');
        Route::patch('projects/{project}/tasks/{task}/approval', [ApprovalController::class, 'update'])->name('projects.tasks.approval.update');
        Route::post('projects/{project}/tasks/{task}/move', [TaskController::class, 'move'])->name('projects.tasks.move');
        Route::post('projects/{project}/tasks/{task}/decline', [TaskController::class, 'decline'])->name('projects.tasks.decline');
        Route::post('projects/{project}/tasks/{task}/accept', [TaskController::class, 'accept'])->name('projects.tasks.accept');

        Route::post('projects/{project}/tasks/{task}/subtasks', [SubtaskController::class, 'store'])->name('projects.tasks.subtasks.store');
        Route::patch('projects/{project}/tasks/{task}/subtasks/{subtask}', [SubtaskController::class, 'update'])->name('projects.tasks.subtasks.update');
        Route::delete('projects/{project}/tasks/{task}/subtasks/{subtask}', [SubtaskController::class, 'destroy'])->name('projects.tasks.subtasks.destroy');

        Route::post('projects/{project}/tasks/{task}/attachments', [AttachmentController::class, 'store'])->name('projects.tasks.attachments.store');
        Route::get('projects/{project}/tasks/{task}/attachments/{attachment}', [AttachmentController::class, 'download'])->name('projects.tasks.attachments.download');
        Route::get('projects/{project}/tasks/{task}/attachments/{attachment}/preview', [AttachmentController::class, 'preview'])->name('projects.tasks.attachments.preview');
        Route::delete('projects/{project}/tasks/{task}/attachments/{attachment}', [AttachmentController::class, 'destroy'])->name('projects.tasks.attachments.destroy');

        Route::post('projects/{project}/tasks/{task}/dependencies', [DependencyController::class, 'store'])->name('projects.tasks.dependencies.store');
        Route::delete('projects/{project}/dependencies/{dependency}', [DependencyController::class, 'destroy'])->name('projects.dependencies.destroy');

        Route::post('projects/{project}/tasks/{task}/comments', [CommentController::class, 'store'])->name('projects.tasks.comments.store');
        Route::post('projects/{project}/tasks/{task}/comments/{comment}/task', [CommentController::class, 'createTask'])->name('projects.tasks.comments.createTask');
        Route::get('projects/{project}/tasks/{task}/comments/{comment}/screenshots/{index}', [CommentController::class, 'screenshot'])->whereNumber('index')->name('projects.tasks.comments.screenshot');
        Route::patch('projects/{project}/tasks/{task}/comments/{comment}', [CommentController::class, 'update'])->name('projects.tasks.comments.update');
        Route::delete('projects/{project}/tasks/{task}/comments/{comment}', [CommentController::class, 'destroy'])->name('projects.tasks.comments.destroy');
    });

// Trashed models can't be found through the workspace's relations, so these
// routes bind them directly and TrashController checks the workspace.
Route::prefix('{current_team}/trash')
    ->middleware(['auth', 'verified', EnsureTeamMembership::class])
    ->name('trash.')
    ->group(function () {
        Route::get('/', [TrashController::class, 'index'])->name('index');
        Route::post('documents/{document}/restore', [TrashController::class, 'restoreDocument'])->name('documents.restore')->withTrashed();
        Route::delete('documents/{document}', [TrashController::class, 'destroyDocument'])->name('documents.destroy')->withTrashed();
        Route::post('tasks/{task}/restore', [TrashController::class, 'restoreTask'])->name('tasks.restore')->withTrashed();
        Route::delete('tasks/{task}', [TrashController::class, 'destroyTask'])->name('tasks.destroy')->withTrashed();
        Route::post('projects/{project}/restore', [TrashController::class, 'restoreProject'])->name('projects.restore')->withTrashed();
        Route::delete('projects/{project}', [TrashController::class, 'destroyProject'])->name('projects.destroy')->withTrashed();
    });

Route::middleware(['auth'])->group(function () {
    Route::inertia('no-workspace', 'no-workspace')->name('no-workspace');
});

// Only a verified address can claim the invitations sent to it.
Route::middleware(['auth', 'verified'])->group(function () {
    Route::post('invitations/{invitation}/accept', [TeamInvitationController::class, 'accept'])->name('invitations.accept');
    Route::delete('invitations/{invitation}', [TeamInvitationController::class, 'decline'])->name('invitations.decline');

    // Where GitHub sends people back after installing the app.
    Route::get('github/setup', [TeamGitHubController::class, 'setup'])->name('github.setup');
});

// Signed by the GitHub App's webhook secret rather than a session.
Route::post('github/webhook', GitHubWebhookController::class)->name('github.webhook');

require __DIR__.'/settings.php';
