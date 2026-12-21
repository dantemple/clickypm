<?php

namespace Tests\Feature\Projects;

use App\Enums\TeamRole;
use App\Enums\ViewType;
use App\Models\Attachment;
use App\Models\Project;
use App\Models\ProjectDocument;
use App\Models\ProjectView;
use App\Models\Task;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProjectDocumentTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $client;

    private Team $team;

    private Project $project;

    private ProjectView $view;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Notification::fake();

        $this->owner = User::factory()->create();
        $this->team = $this->owner->currentTeam;
        $this->client = User::factory()->create();
        $this->team->members()->attach($this->client, ['role' => TeamRole::Client->value]);
        $this->project = Project::factory()->for($this->team)->create();
        $this->view = $this->project->views()->create(['name' => 'Documents', 'type' => ViewType::Documents, 'position' => 9]);
    }

    private function document(string $name = 'brief.pdf', bool $shared = false): ProjectDocument
    {
        $document = ProjectDocument::store($this->project, UploadedFile::fake()->create($name, 20, 'application/pdf'), $this->owner);
        $document->update(['shared_with_clients' => $shared]);

        return $document;
    }

    /**
     * @param  array<int, mixed>  $extra
     */
    private function url(string $action, array $extra = []): string
    {
        return route("projects.documents.{$action}", [$this->team, $this->project, ...$extra]);
    }

    private function comment(Task $task, bool $internal = false): void
    {
        $this->actingAs($this->owner)->post(route('projects.tasks.comments.store', [$this->team, $this->project, $task]), [
            'body' => 'See this',
            'is_internal' => $internal,
            'screenshots' => [UploadedFile::fake()->image('a.png'), UploadedFile::fake()->image('b.png')],
        ])->assertSessionHasNoErrors();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function files(User $user): array
    {
        return $this->actingAs($user)
            ->get(route('projects.views.show', [$this->team, $this->project, $this->view]))
            ->assertOk()
            ->inertiaProps()['documents'];
    }

    public function test_a_documents_view_can_be_added()
    {
        $this->actingAs($this->owner)
            ->post(route('projects.views.store', [$this->team, $this->project]), ['type' => 'documents'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Documents', $this->project->views()->get()->last()->name);
    }

    public function test_the_team_can_upload_download_share_and_delete_documents()
    {
        $this->actingAs($this->owner)->post($this->url('store'), ['files' => [
            UploadedFile::fake()->image('logo.png'),
            UploadedFile::fake()->create('contract.pdf', 200, 'application/pdf'),
        ]])->assertRedirect()->assertSessionHasNoErrors();

        [$image, $pdf] = $this->project->documents()->orderBy('id')->get();

        Storage::disk('local')->assertExists($pdf->path);
        $this->assertFalse($pdf->shared_with_clients);
        $this->get($this->url('download', [$pdf]))->assertOk()->assertDownload('contract.pdf');
        $this->get($this->url('preview', [$image]))->assertOk()->assertHeader('Content-Type', 'image/png');
        // Only images are ever shown in the browser.
        $this->get($this->url('preview', [$pdf]))->assertNotFound();

        $this->patch($this->url('update', [$pdf]), ['shared_with_clients' => true])->assertSessionHasNoErrors();
        $this->assertTrue($pdf->refresh()->shared_with_clients);

        $this->delete($this->url('destroy', [$pdf]))->assertRedirect();
        $this->assertModelMissing($pdf);
        Storage::disk('local')->assertMissing($pdf->path);
    }

    public function test_files_that_are_too_big_are_refused()
    {
        $this->actingAs($this->owner)
            ->post($this->url('store'), ['files' => [UploadedFile::fake()->create('huge.zip', Attachment::MAX_KILOBYTES + 1)]])
            ->assertSessionHasErrors('files.0');

        $this->assertSame(0, $this->project->documents()->count());
    }

    public function test_the_view_gathers_documents_task_files_and_comment_screenshots_newest_first()
    {
        $task = Task::factory()->for($this->project)->create();
        $this->travelTo('2026-12-01 09:00:00');
        $this->document();
        $this->travelTo('2026-12-02 09:00:00');
        Attachment::store($task, UploadedFile::fake()->image('mockup.png'), $this->client);
        $this->travelTo('2026-12-03 09:00:00');
        $this->comment($task);

        $files = $this->files($this->owner);

        $this->assertSame(['screenshot', 'screenshot', 'attachment', 'document'], array_column($files, 'source'));
        $this->assertSame("Screenshot on {$this->project->key}-{$task->number}", $files[0]['name']);
        $this->assertNotNull($files[0]['comment_id']);
        $this->assertSame($task->id, $files[2]['task']['id']);
        $this->assertSame($this->client->name, $files[2]['user']['name']);

        foreach ($files as $file) {
            $this->get($file['download_url'])->assertOk();
        }
    }

    public function test_other_views_do_not_load_the_files()
    {
        $this->document();

        $this->actingAs($this->owner)
            ->get(route('projects.views.show', [$this->team, $this->project, $this->project->views->first()]))
            ->assertInertia(fn ($page) => $page->where('documents', []));
    }

    public function test_clients_only_get_what_is_meant_for_them()
    {
        $task = Task::factory()->for($this->project)->create();
        $request = Task::factory()->for($this->project)->create(['needs_triage' => true, 'created_by' => $this->owner->id]);
        $private = $this->document('costs.pdf');
        $shared = $this->document('brief.pdf', shared: true);
        Attachment::store($task, UploadedFile::fake()->image('mockup.png'), $this->owner);
        Attachment::store($request, UploadedFile::fake()->image('someone-elses.png'), $this->owner);
        $this->comment($task, internal: true);

        $this->assertCount(6, $this->files($this->owner));
        $this->assertEqualsCanonicalizing(['brief.pdf', 'mockup.png'], array_column($this->files($this->client), 'name'));

        $this->get($this->url('download', [$shared]))->assertOk();
        $this->get($this->url('download', [$private]))->assertForbidden();
        $this->get($this->url('preview', [$private]))->assertForbidden();

        $this->project->update(['hidden_from_clients' => true]);
        $this->get($this->url('download', [$shared]))->assertForbidden();
    }

    public function test_clients_and_outsiders_cannot_change_documents()
    {
        $document = $this->document(shared: true);

        foreach ([$this->client, User::factory()->create()] as $user) {
            $this->actingAs($user);
            $this->post($this->url('store'), ['files' => [UploadedFile::fake()->create('a.pdf', 1)]])->assertForbidden();
            $this->patch($this->url('update', [$document]), ['shared_with_clients' => false])->assertForbidden();
            $this->delete($this->url('destroy', [$document]))->assertForbidden();
        }

        $this->get($this->url('download', [$document]))->assertForbidden();
        $this->assertTrue($document->refresh()->shared_with_clients);
    }

    public function test_a_document_is_only_reachable_through_its_own_project()
    {
        $other = Project::factory()->for($this->team)->create();
        $document = $this->document();

        $this->actingAs($this->owner)
            ->get(route('projects.documents.download', [$this->team, $other, $document]))
            ->assertNotFound();
    }

    public function test_files_on_trashed_tasks_are_left_out()
    {
        $task = Task::factory()->for($this->project)->create();
        Attachment::store($task, UploadedFile::fake()->image('mockup.png'), $this->owner);
        $this->comment($task);
        $task->delete();

        $this->assertSame([], $this->files($this->owner));
    }

    public function test_deleting_the_project_for_good_removes_its_documents()
    {
        $document = $this->document();

        $this->project->delete();
        Storage::disk('local')->assertExists($document->path);

        $this->project->forceDelete();
        $this->assertModelMissing($document);
        Storage::disk('local')->assertMissing($document->path);
    }
}
