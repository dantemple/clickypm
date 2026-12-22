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
use App\Notifications\DocumentRenewal;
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
        $this->assertSoftDeleted($pdf);
        Storage::disk('local')->assertExists($pdf->path);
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

    public function test_organising_files_preserves_original_names_and_other_bulk_fields(): void
    {
        $this->actingAs($this->owner);
        $url = route('projects.document-labels.store', [$this->team, $this->project]);
        foreach (['category' => 'Insurance', 'tag' => 'Renewable'] as $kind => $name) {
            $this->post($url, compact('kind', 'name') + ['color' => '#112233', 'icon' => 'shield'])->assertSessionHasNoErrors();
        }
        [$category,$tag] = $this->project->documentLabels()->orderBy('id')->get();
        $this->post($this->url('store'), ['files' => [UploadedFile::fake()->create('original.pdf', 1)], 'category_id' => $category->id, 'tag_ids' => [$tag->id]])->assertSessionHasNoErrors();
        $first = $this->project->documents()->firstOrFail();
        $this->assertSame($category->id, $first->category_id);
        $this->assertSame([$tag->id], $first->tags->modelKeys());
        $second = $this->document();
        $this->patch($this->url('bulk'), ['ids' => [$first->id], 'display_name' => 'Public liability', 'expires_on' => '2028-06-01'])->assertSessionHasNoErrors();
        $this->patch($this->url('bulk'), ['ids' => [$first->id, $second->id], 'category_id' => $category->id, 'tag_mode' => 'add', 'tag_ids' => [$tag->id]])->assertSessionHasNoErrors();
        $this->assertSame('original.pdf', $first->refresh()->name);
        $this->assertSame('Public liability', $first->display_name);
        $this->assertSame('2028-06-01', $first->expires_on->toDateString());
        $this->assertSame([$tag->id], $second->tags->modelKeys());
        $this->patch($this->url('bulk'), ['ids' => [$second->id], 'tag_mode' => 'remove', 'tag_ids' => [$tag->id]])->assertSessionHasNoErrors();
        $this->assertEmpty($second->refresh()->tags);
        $this->delete(route('projects.document-labels.destroy', [$this->team, $this->project, $category]))->assertRedirect();
        $this->assertNull($first->refresh()->category_id);
        $this->assertSame([$tag->id], $first->tags->modelKeys());
    }

    public function test_clients_only_receive_labels_on_shared_files_and_no_reminder_settings(): void
    {
        $shared = $this->document(shared: true);
        $private = $this->document();
        foreach ([$shared, $private] as $doc) {
            $label = $this->project->documentLabels()->create(['kind' => 'category', 'name' => $doc->id.' label', 'color' => '#abcdef']);
            $doc->update(['category_id' => $label->id, 'expires_on' => '2028-01-01', 'remind_user_id' => $this->owner->id, 'remind_days' => 7]);
        }
        $props = $this->actingAs($this->client)->get(route('projects.views.show', [$this->team, $this->project, $this->view]))->assertOk()->inertiaProps();
        $this->assertSame([$shared->category_id], array_column($props['documentLabels'], 'id'));
        $this->assertArrayNotHasKey('remind_user_id', $props['documents'][0]);
        $this->patch($this->url('bulk'), ['ids' => [$shared->id], 'display_name' => 'changed'])->assertForbidden();
        $this->post(route('projects.document-labels.store', [$this->team, $this->project]))->assertForbidden();
    }

    public function test_labels_documents_and_recipients_are_scoped(): void
    {
        $other = Project::factory()->for($this->team)->create();
        $label = $other->documentLabels()->create(['kind' => 'category', 'name' => 'Private', 'color' => '#abcdef']);
        $foreign = ProjectDocument::store($other, UploadedFile::fake()->create('other.pdf', 1), $this->owner);
        $doc = $this->document();
        $this->actingAs($this->owner);
        $this->patch($this->url('bulk'), ['ids' => [$doc->id], 'category_id' => $label->id, 'remind_user_id' => $this->client->id, 'remind_days' => 7])->assertSessionHasErrors(['category_id', 'remind_user_id']);
        $this->patch($this->url('bulk'), ['ids' => [$doc->id, $foreign->id], 'expires_on' => '2028-01-01'])->assertNotFound();
        $this->assertNull($doc->refresh()->expires_on);
        $this->delete(route('projects.document-labels.destroy', [$this->team, $this->project, $label]))->assertNotFound();
    }

    public function test_document_view_saves_filters_and_sort_order(): void
    {
        $settings = ['layout' => 'grid', 'kind' => 'pdf', 'source' => 'document', 'sort' => 'expiry', 'category' => 0, 'expiry' => '30', 'tags' => []];
        $url = route('projects.views.update', [$this->team, $this->project, $this->view]);
        $this->actingAs($this->owner)->patch($url, ['settings' => ['library' => $settings]])->assertSessionHasNoErrors();
        $this->assertEquals($settings, $this->view->refresh()->settings['library']);
        $this->patch($url, ['settings' => ['library' => ['expiry' => 'invalid', 'layout' => 'invalid']]])->assertSessionHasErrors(['settings.library.expiry', 'settings.library.layout']);
    }

    public function test_renewal_email_is_sent_once_per_schedule_and_new_expiry_rearms_it(): void
    {
        $this->travelTo(now()->startOfDay());
        $doc = $this->document();
        $this->actingAs($this->owner);
        $data = ['ids' => [$doc->id], 'remind_days' => 14, 'remind_user_id' => $this->owner->id];
        $this->patch($this->url('bulk'), $data)->assertSessionHasErrors('expires_on');
        $this->patch($this->url('bulk'), $data + ['expires_on' => today()->addDays(15)->toDateString()])->assertSessionHasNoErrors();
        $this->artisan('documents:send-renewal-reminders')->assertSuccessful();
        Notification::assertNothingSent();
        $this->travel(1)->day();
        $this->artisan('documents:send-renewal-reminders')->assertSuccessful();
        $this->artisan('documents:send-renewal-reminders')->assertSuccessful();
        Notification::assertSentToTimes($this->owner, DocumentRenewal::class, 1);
        $this->assertNotNull($doc->refresh()->reminded_at);
        $email = Notification::sent($this->owner, DocumentRenewal::class)->first()->toMail($this->owner);
        $this->assertSame(route('projects.views.show', [$this->team, $this->project, $this->view, 'document' => $doc->id]), $email->actionUrl);
        $this->assertStringContainsString($doc->name, $email->render()->toHtml());
        $this->assertStringContainsString($doc->expires_on->toFormattedDateString(), $email->render()->toHtml());
        $this->patch($this->url('bulk'), ['ids' => [$doc->id], 'expires_on' => today()->addDays(5)->toDateString()])->assertSessionHasNoErrors();
        $this->artisan('documents:send-renewal-reminders')->assertSuccessful();
        Notification::assertSentToTimes($this->owner, DocumentRenewal::class, 2);
        $this->patch($this->url('bulk'), ['ids' => [$doc->id], 'expires_on' => null])->assertSessionHasNoErrors();
        $this->assertNull($doc->refresh()->remind_days);
        $this->assertNull($doc->remind_user_id);
    }

    public function test_expired_archived_and_inaccessible_documents_do_not_send(): void
    {
        $data = ['renewal_mode' => 'both', 'remind_days' => 30, 'remind_user_id' => $this->owner->id];
        $this->document()->update($data + ['expires_on' => today()->subDay()]);
        $doc = $this->document();
        $doc->update($data + ['expires_on' => today()]);
        $this->project->forceFill(['archived_at' => now()])->save();
        $this->artisan('documents:send-renewal-reminders')->assertSuccessful();
        $this->project->forceFill(['archived_at' => null])->save();
        $doc->update(['remind_user_id' => $this->client->id]);
        $this->artisan('documents:send-renewal-reminders')->assertSuccessful();
        Notification::assertNothingSent();
        $this->assertDatabaseCount('document_renewals', 0);
    }

    public function test_automatic_renewal_tasks_link_both_ways_and_run_once_per_expiry(): void
    {
        $this->project->update(['hidden_from_clients' => false]);
        $doc = $this->document('Private policy.pdf');
        $this->actingAs($this->owner);
        $expiry = today()->addDays(8);
        $data = ['ids' => [$doc->id], 'notes' => 'Internal broker reference', 'renewal_mode' => 'task', 'remind_user_id' => $this->owner->id, 'remind_days' => 7, 'expires_on' => $expiry->toDateString()];
        $this->patch($this->url('bulk'), $data)->assertSessionHasNoErrors();
        $this->artisan('documents:send-renewal-reminders')->assertSuccessful();
        $this->assertCount(0, $doc->renewalTasks()->get());
        $this->travel(1)->day();
        $this->artisan('documents:send-renewal-reminders')->assertSuccessful();
        $this->artisan('documents:send-renewal-reminders')->assertSuccessful();
        Notification::assertNothingSent();
        $task = $doc->renewalTasks()->sole();
        $this->assertSame($expiry->toDateString(), $task->due_date->toDateString());
        $this->assertSame($this->owner->id, $task->assignee_id);
        $this->assertSame($this->project->id, $task->project_id);
        $this->assertStringNotContainsString('Private policy', $task->title);
        $this->assertNull($task->description);
        $file = $this->files($this->owner)[0];
        $this->assertSame($task->id, $file['renewals'][0]['id']);
        $this->assertSame('Internal broker reference', $file['notes']);
        $url = route('projects.views.show', [$this->team, $this->project, $this->view, 'task' => $task->id]);
        $this->get($url)->assertInertia(fn ($page) => $page->where('renewalDocument.name', $doc->name));
        $this->actingAs($this->client)->get($url)->assertInertia(fn ($page) => $page->where('renewalDocument', null));
        $doc->update(['shared_with_clients' => true]);
        $shared = $this->files($this->client)[0];
        foreach (['notes', 'renewals', 'renewal_mode', 'remind_user_id'] as $key) {
            $this->assertArrayNotHasKey($key, $shared);
        }

        $doc->update(['renewal_mode' => 'both', 'remind_days' => 30]);
        $this->artisan('documents:send-renewal-reminders')->assertSuccessful();
        Notification::assertSentToTimes($this->owner, DocumentRenewal::class, 1);
        $this->assertSame(1, $doc->renewalTasks()->count());
        $this->actingAs($this->owner)->patch($this->url('bulk'), ['ids' => [$doc->id], 'expires_on' => today()->addDays(20)->toDateString()])->assertSessionHasNoErrors();
        $this->artisan('documents:send-renewal-reminders')->assertSuccessful();
        $this->assertSame(2, $doc->renewalTasks()->count());
        Notification::assertSentToTimes($this->owner, DocumentRenewal::class, 2);
        $doc->renewalTasks()->first()->delete();
        $this->artisan('documents:send-renewal-reminders')->assertSuccessful();
        $this->assertSame(1, $doc->renewalTasks()->count());
        $this->assertTrue($this->files($this->owner)[0]['task_generated']);
    }

    public function test_document_pdf_bytes_obey_sharing_and_cannot_be_requested_for_other_formats(): void
    {
        $doc = $this->document();
        $url = $this->files($this->owner)[0]['pdf_url'];
        $this->get($url)->assertOk()->assertDownload($doc->name)->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($this->client)->get($url)->assertForbidden();
        $doc->update(['shared_with_clients' => true]);
        $this->get($url)->assertOk();
        $doc->update(['mime_type' => 'text/html']);
        $this->get($url)->assertNotFound();
        $this->assertNull($this->files($this->owner)[0]['pdf_url']);
    }

    public function test_external_download_requires_an_active_signed_link_but_no_login(): void
    {
        $this->freezeTime();
        $doc = $this->document();
        $this->actingAs($this->owner)->post($this->url('link.store', [$doc]), ['hours' => 1])->assertSessionHasNoErrors();
        $link = $this->files($this->owner)[0]['external_link'];
        $this->assertSame(now()->addHour()->toIso8601String(), $link['expires_at']);
        $this->assertFalse($doc->refresh()->shared_with_clients);
        $this->app['auth']->forgetGuards();
        $this->assertGuest();
        $this->get($link['url'])->assertOk()->assertDownload('brief.pdf')
            ->assertHeader('Content-Type', 'application/octet-stream')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Cache-Control', 'no-store, private');
        $this->get($link['url'].'&extra=1')->assertNotFound();
        $this->get(route('shared.documents.download', $doc->link_id))->assertNotFound();
        $this->travel(1)->hour();
        $this->get($link['url'])->assertNotFound();
        $this->assertNull($this->files($this->owner)[0]['external_link']);
    }

    public function test_external_links_are_separate_from_client_access_and_can_be_replaced_and_revoked(): void
    {
        $doc = $this->document(shared: true);
        $url = $this->url('link.store', [$doc]);
        $this->actingAs($this->owner)->post($url, ['hours' => 48])->assertSessionHasErrors('hours');
        $this->post($url, ['hours' => 24])->assertSessionHasNoErrors();
        $first = $doc->refresh()->externalLink()['url'];
        $this->assertArrayNotHasKey('external_link', $this->files($this->client)[0]);
        $this->post($url, ['hours' => 24])->assertForbidden();
        $this->delete($url)->assertForbidden();
        $this->actingAs($this->owner)->post($url, ['hours' => 168])->assertSessionHasNoErrors();
        $second = $doc->refresh()->externalLink()['url'];
        $this->get($first)->assertNotFound();
        $this->get($second)->assertOk();
        $this->delete($url)->assertRedirect();
        $this->get($second)->assertNotFound();
        $this->assertTrue($doc->refresh()->shared_with_clients);
        $this->assertNull($doc->link_id);
        $other = Project::factory()->for($this->team)->create();
        $this->post(route('projects.documents.link.store', [$this->team, $other, $doc]), ['hours' => 1])->assertNotFound();
    }

    public function test_external_links_are_invalidated_when_a_project_leaves_active_use(): void
    {
        $this->actingAs($this->owner);
        $doc = $this->document();
        $issue = function () use ($doc) {
            $this->post($this->url('link.store', [$doc]), ['hours' => 720])->assertSessionHasNoErrors();

            return $doc->refresh()->externalLink()['url'];
        };
        $archived = $issue();
        $this->project->forceFill(['archived_at' => now()])->save();
        $this->post($this->url('link.store', [$doc]), ['hours' => 1])->assertForbidden();
        $this->project->forceFill(['archived_at' => null])->save();
        $this->get($archived)->assertNotFound();
        $deleted = $issue();
        $this->project->delete();
        $this->project->restore();
        $this->get($deleted)->assertNotFound();
        $moved = $issue();
        $this->project->forceFill(['team_id' => Team::factory()->create()->id])->save();
        $this->get($moved)->assertNotFound();
    }

    public function test_replacement_keeps_history_and_completes_only_the_matching_renewal(): void
    {
        $this->project->update(['hidden_from_clients' => false]);
        $doc = $this->document(shared: true);
        $expiry = today()->addDays(6)->toDateString();
        $doc->update(['expires_on' => $expiry, 'remind_days' => 7, 'remind_user_id' => $this->owner->id, 'renewal_mode' => 'both', 'notes' => 'Broker']);
        $this->artisan('documents:send-renewal-reminders')->assertSuccessful();
        $task = $doc->renewalTasks()->sole();
        $this->actingAs($this->owner)->post($this->url('link.store', [$doc]), ['hours' => 1])->assertRedirect();
        $link = $doc->refresh()->externalLink()['url'];
        $url = $this->url('versions.store', [$doc]);
        $payload = ['version' => 1, 'expires_on' => today()->addYear()->toDateString()];
        $pdf = fn () => UploadedFile::fake()->create('next.pdf', 5, 'application/pdf');
        $this->post($url, [...$payload, 'file' => $pdf(), 'complete_task_id' => -1])->assertSessionHasErrors('complete_task_id');
        $this->post($url, [...$payload, 'file' => $pdf(), 'complete_task_id' => $task->id])->assertSessionHasNoErrors();
        $this->assertNotNull($task->refresh()->completed_at);
        $this->assertNull($doc->refresh()->reminded_at);
        $this->assertSame('Broker', $doc->notes);
        $this->assertSame(2, $doc->version);
        $this->post($url, [...$payload, 'file' => $pdf()])->assertSessionHasErrors('file');
        $this->assertCount(2, Storage::disk('local')->allFiles());
        $this->get($link)->assertNotFound();
        $file = $this->files($this->owner)[0];
        $this->assertSame('Uploaded version 2', $file['events'][0]['action']);
        $old = $file['versions'][0];
        $this->assertSame($expiry, $old['expires_on']);
        $this->get($old['url'])->assertDownload('brief.pdf');
        $this->get($this->url('versions.download', [$this->document(), $old['id']]))->assertNotFound();
        $client = $this->files($this->client)[0];
        $this->assertArrayNotHasKey('events', $client);
        $this->assertArrayNotHasKey('versions', $client);
        $this->get($old['url'])->assertForbidden();
        $this->get($this->url('download', [$doc]))->assertDownload('next.pdf');
    }

    public function test_restricted_access_controls_discovery_sharing_reminders_and_trash(): void
    {
        $member = User::factory()->create();
        $this->team->members()->attach($member, ['role' => TeamRole::Member->value]);
        $member->switchTeam($this->team);
        $doc = $this->document(shared: true);
        $doc->update(['expires_on' => today(), 'remind_days' => 7, 'remind_user_id' => $member->id]);
        $access = $this->url('access', [$doc]);
        $this->actingAs($this->owner)->post($this->url('link.store', [$doc]), ['hours' => 1])->assertRedirect();
        $this->patch($access, ['restricted' => true, 'members' => [$this->client->id]])->assertSessionHasErrors('members.0');
        $this->patch($access, ['restricted' => true, 'members' => [$member->id]])->assertSessionHasNoErrors();
        $this->assertFalse($doc->refresh()->shared_with_clients);
        $this->assertNull($doc->link_id);
        $this->assertFalse($this->files($member)[0]['can_manage_access']);
        $this->patch($access, ['restricted' => false])->assertForbidden();
        $this->actingAs($this->owner)->patch($access, ['restricted' => true])->assertSessionHasNoErrors();
        $this->assertNull($doc->refresh()->remind_user_id);
        $this->assertEmpty($this->files($member));
        $this->get($this->url('download', [$doc]))->assertForbidden();
        $this->get($this->url('preview', [$doc]))->assertForbidden();
        $this->patch($this->url('bulk'), ['ids' => [$doc->id], 'notes' => 'Changed'])->assertNotFound();
        $this->post($this->url('link.store', [$doc]), ['hours' => 1])->assertForbidden();
        $this->delete($this->url('destroy', [$doc]))->assertForbidden();
        $this->actingAs($this->owner)->delete($this->url('destroy', [$doc]))->assertRedirect();
        $this->actingAs($member)->post(route('trash.documents.restore', [$this->team, $doc]))->assertForbidden();
        $this->delete(route('trash.documents.destroy', [$this->team, $doc]))->assertForbidden();
    }

    public function test_archive_pauses_renewals_and_trash_retains_all_versions_for_thirty_days(): void
    {
        $doc = $this->document(shared: true);
        $path = $doc->path;
        $doc->update(['expires_on' => today()->addDay(), 'remind_days' => 7, 'remind_user_id' => $this->owner->id]);
        $this->actingAs($this->owner)->post($this->url('versions.store', [$doc]), ['file' => UploadedFile::fake()->image('new.png'), 'version' => 1])->assertSessionHasNoErrors();
        $this->patch($this->url('archive', [$doc]), ['archived' => true])->assertRedirect();
        $this->assertFalse($doc->refresh()->shared_with_clients);
        $this->artisan('documents:send-renewal-reminders')->assertSuccessful();
        Notification::assertNothingSent();
        $this->patch($this->url('archive', [$doc]), ['archived' => false])->assertRedirect();
        $this->artisan('documents:send-renewal-reminders')->assertSuccessful();
        Notification::assertSentTo($this->owner, DocumentRenewal::class);
        $this->delete($this->url('destroy', [$doc]))->assertRedirect();
        $this->get($this->url('download', [$doc]))->assertNotFound();
        $restore = route('trash.documents.restore', [$this->team, $doc]);
        $this->travel(29)->days();
        $this->post($restore)->assertRedirect();
        $this->assertSame(1, $doc->refresh()->versions()->count());
        $this->delete($this->url('destroy', [$doc]))->assertRedirect();
        $active = $this->document();
        $this->travel(31)->days();
        $this->post($restore)->assertGone();
        $this->artisan('model:prune', ['--model' => [ProjectDocument::class]])->assertSuccessful();
        $this->assertModelMissing($doc);
        Storage::disk('local')->assertMissing([$path, $doc->path])->assertExists($active->path);
    }
}
