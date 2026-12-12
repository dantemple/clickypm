<?php

namespace Tests\Feature\Projects;

use App\Enums\CustomFieldType;
use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskDependency;
use App\Models\Team;
use App\Models\User;
use App\Notifications\Tasks\ApprovalChanged;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CollaborationTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $owner;

    private User $client;

    private Project $project;

    private Task $task;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->owner = User::factory()->create();
        $this->team = $this->owner->currentTeam;
        $this->client = $this->client();
        $this->project = Project::factory()->for($this->team)->create();
        $this->task = Task::factory()->for($this->project)->create();
        $this->actingAs($this->owner);
    }

    private function client(): User
    {
        $client = User::factory()->create();
        $this->team->members()->attach($client, ['role' => TeamRole::Client->value]);
        $client->switchTeam($this->team);

        return $client;
    }

    private function url(string $action, mixed ...$args): string
    {
        return route('projects.tasks.'.$action, [$this->team, $this->project, $this->task, ...$args]);
    }

    private function viewUrl(Task $task): string
    {
        return route('projects.views.show', [$this->team, $this->project, $this->project->views->first(), 'task' => $task->id]);
    }

    public function test_comment_links_work_in_both_directions_and_respect_visibility(): void
    {
        $comment = $this->task->comments()->create(['body' => 'Smaller logo', 'user_id' => $this->client->id]);
        $url = $this->url('comments.createTask', $comment);
        $this->actingAs($this->client)->post($url, ['title' => 'Logo'])->assertForbidden();
        $this->actingAs($this->owner)->post($url, ['title' => 'Logo', 'description' => 'Smaller logo', 'assignee_id' => $this->owner->id, 'due_date' => '2027-03-05'])->assertSessionHasNoErrors();
        $new = $comment->linkedTasks()->sole();
        $this->assertSame($this->owner->id, $new->assignee_id);
        $this->assertSame('2027-03-05', $new->due_date->toDateString());
        $this->actingAs($this->client)->get($this->viewUrl($this->task))
            ->assertInertia(fn (Assert $page) => $page->where('comments.0.linked_tasks.0.id', $new->id));
        $this->get($this->viewUrl($new))->assertInertia(fn (Assert $page) => $page->where('sourceComment.author', $this->client->name));

        $comment->update(['is_internal' => true]);
        $this->get($this->viewUrl($new))->assertInertia(fn (Assert $page) => $page->where('sourceComment', null));
        $comment->delete();
        $this->assertNull($new->refresh()->source_comment_id);
    }

    public function test_screenshots_are_private_to_their_comment_and_cleaned_up(): void
    {
        $disk = Storage::fake(config('filesystems.attachments'));
        $this->post($this->url('comments.store'), ['is_internal' => true, 'screenshots' => [UploadedFile::fake()->image('screen.png')]])->assertSessionHasNoErrors();
        $comment = $this->task->comments()->sole();
        $path = $comment->screenshots[0]['path'];
        $disk->assertExists($path);
        $this->assertSame(0, $this->task->attachments()->count());
        $url = $this->url('comments.screenshot', $comment, 0);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->actingAs($this->client)->get($url)->assertForbidden();
        $this->get($this->viewUrl($this->task))->assertInertia(fn (Assert $page) => $page->has('comments', 0));
        $this->actingAs($this->owner)->delete($this->url('comments.destroy', $comment))->assertRedirect();
        $disk->assertMissing($path);
    }

    public function test_clients_can_paste_images_alongside_text_but_non_images_are_rejected(): void
    {
        Storage::fake(config('filesystems.attachments'));
        $this->actingAs($this->client)->post($this->url('comments.store'), ['body' => 'Look here', 'screenshots' => [UploadedFile::fake()->create('file.pdf', 5, 'application/pdf')]])->assertSessionHasErrors('screenshots.0');
        $this->post($this->url('comments.store'), ['body' => 'Look here', 'screenshots' => [UploadedFile::fake()->image('screen.png')]])->assertSessionHasNoErrors();
        $this->get($this->viewUrl($this->task))->assertInertia(fn (Assert $page) => $page->where('comments.0.screenshot_count', 1)->where('comments.0.body', 'Look here'));
        $this->get($this->url('comments.screenshot', $this->task->comments()->sole(), 0))->assertOk();
    }

    public function test_task_duplicate_is_fresh_and_project_copy_remaps_relationships(): void
    {
        $this->task->update(['status_id' => $this->project->statuses->firstWhere('is_done', true)->id, 'assignee_id' => $this->owner->id, 'progress' => 100]);
        $this->task->subtasks()->create(['title' => 'Check', 'position' => 1, 'completed_at' => now()]);
        $this->task->comments()->create(['body' => 'Private history', 'user_id' => $this->owner->id]);
        $tag = $this->project->tags()->create(['name' => 'Design', 'color' => '#ffffff']);
        $this->task->tags()->attach($tag);
        $field = $this->team->customFields()->create(['name' => 'Brief', 'type' => CustomFieldType::Text]);
        $this->project->customFields()->attach($field);
        $this->task->customFieldValues()->create(['custom_field_id' => $field->id, 'value' => 'Landing']);
        $this->project->views()->first()->update(['settings' => ['filters' => ['tags' => [$tag->id], 'assignees' => [$this->owner->id], 'due' => 'today']]]);
        $projectUrl = route('projects.duplicate', [$this->team, $this->project]);
        $this->actingAs($this->client)->post($this->url('duplicate'), ['title' => 'Other'])->assertForbidden();
        $this->post($projectUrl, ['name' => 'Copy'])->assertForbidden();
        $this->actingAs($this->owner)->post($this->url('duplicate'), ['title' => 'Fresh'])->assertRedirect();
        $copy = $this->project->tasks()->where('title', 'Fresh')->sole();
        $this->assertNull($copy->completed_at);
        $this->assertNull($copy->due_date);
        $this->assertNull($copy->assignee_id);
        $this->assertNull($copy->subtasks()->sole()->completed_at);
        $this->assertSame(0, $copy->progress);
        $this->assertSame(0, $copy->comments()->count());
        $this->assertSame('Landing', $copy->customFieldValues()->sole()->value);
        TaskDependency::firstOrCreate(['successor_id' => $this->task->id, 'predecessor_id' => $copy->id], ['type' => 'finish_to_start', 'lag_days' => 0]);
        Task::factory()->for($this->project)->create(['needs_triage' => true]);
        $this->post($projectUrl, ['name' => 'Copy'])->assertRedirect()->assertSessionHasNoErrors();
        $new = $this->team->projects()->where('name', 'Copy')->sole();
        $this->assertTrue($new->hidden_from_clients);
        $this->assertSame(2, $new->tasks()->count());
        $this->assertNotSame($tag->id, $new->tags()->sole()->id);
        $this->assertArrayNotHasKey('assignees', $new->views()->sole()->settings['filters']);
        $this->assertArrayNotHasKey('due', $new->views()->sole()->settings['filters']);
        $this->assertSame($new->tags()->sole()->id, $new->views()->sole()->settings['filters']['tags'][0]);
        $this->assertSame($new->id, $new->dependencies()->sole()->predecessor->project_id);
        $this->assertSame($new->id, $new->dependencies()->sole()->successor->project_id);
        $this->assertSame($new->id, $new->tasks()->first()->tags()->sole()->project_id);
    }

    public function test_approvals_are_optional_revision_bound_and_only_the_selected_client_can_decide(): void
    {
        $url = $this->url('approval.store');
        $data = ['reviewer_id' => $this->client->id];
        $this->post($url, $data)->assertNotFound();
        $this->team->update(['features' => ['approvals' => true]]);
        $this->post($url, ['reviewer_id' => $this->owner->id])->assertSessionHasErrors('reviewer_id');
        $this->post($url, $data)->assertSessionHasNoErrors();
        Notification::assertSentTo($this->client, ApprovalChanged::class);
        $first = $this->task->refresh()->approval['id'];
        $this->post($url, $data)->assertSessionHasErrors('reviewer_id');
        $this->actingAs($this->client())->patch($url, ['state' => 'approved', 'id' => $first])->assertForbidden();
        $this->actingAs($this->client)->post($url, $data)->assertForbidden();
        $this->get(route('dashboard', $this->team))->assertInertia(fn (Assert $page) => $page
            ->where('clientWork.0.group', 'attention')->where('clientWork.0.id', $this->task->id));
        $this->patch($url, ['state' => 'changes', 'id' => $first])->assertSessionHasErrors('reason');
        $this->patch($url, ['state' => 'changes', 'id' => $first, 'reason' => 'Update logo'])->assertSessionHasNoErrors();
        Notification::assertSentTo($this->owner, ApprovalChanged::class);
        $this->assertSame('Update logo', $this->task->refresh()->approval['reason']);
        $this->actingAs($this->owner)->post($url, $data)->assertSessionHasNoErrors();
        $second = $this->task->refresh()->approval['id'];
        $this->actingAs($this->client)->patch($url, ['state' => 'approved', 'id' => $first])->assertSessionHasErrors('id');
        $this->patch($url, ['state' => 'approved', 'id' => $second])->assertSessionHasNoErrors();
        $this->assertSame('approved', $this->task->refresh()->approval['state']);
        $this->assertSame($this->client->id, $this->task->activities()->where('type', 'approval_approved')->sole()->user_id);
        $this->team->update(['features' => []]);
        $this->get($this->viewUrl($this->task))->assertInertia(fn (Assert $page) => $page->where('approval', null));
        $this->assertSame('approved', $this->task->refresh()->approval['state']);
        $this->task->update(['description' => 'Another version']);
        $this->assertNull($this->task->refresh()->approval);
    }

    public function test_cancelling_or_changing_files_invalidates_pending_approvals(): void
    {
        Storage::fake(config('filesystems.attachments'));
        $this->team->update(['features' => ['approvals' => true]]);
        $url = $this->url('approval.store');
        $data = ['reviewer_id' => $this->client->id];
        $this->post($url, $data)->assertSessionHasNoErrors();
        $first = $this->task->refresh()->approval['id'];
        $this->patch($url, ['id' => $first, 'state' => 'cancelled'])->assertSessionHasNoErrors();
        $this->assertNull($this->task->refresh()->approval);
        $this->post($url, $data)->assertSessionHasNoErrors();
        $this->post($this->url('attachments.store'), ['files' => [UploadedFile::fake()->image('new.png')]])->assertSessionHasNoErrors();
        $this->assertNull($this->task->refresh()->approval);
        $this->post($url, $data)->assertSessionHasNoErrors();
        $this->delete($this->url('attachments.destroy', $this->task->attachments()->sole()))->assertRedirect();
        $this->assertNull($this->task->refresh()->approval);
    }

    public function test_client_dashboard_only_shows_visible_work_and_own_requests(): void
    {
        $this->task->update(['needs_triage' => true, 'created_by' => $this->client->id]);
        Task::factory()->for($this->project)->create(['needs_triage' => true, 'created_by' => $this->client()->id]);
        $hidden = Project::factory()->for($this->team)->create(['hidden_from_clients' => true]);
        Task::factory()->for($hidden)->create(['assignee_id' => $this->client->id]);
        $this->actingAs($this->client)->get(route('dashboard', $this->team))->assertInertia(fn (Assert $page) => $page
            ->has('clientWork', 1)->where('clientWork.0.label', 'Awaiting review')->missing('myTasks'));
        $this->actingAs($this->owner)->get(route('dashboard', $this->team))->assertInertia(fn (Assert $page) => $page->missing('clientWork')->has('myTasks'));
    }
}
