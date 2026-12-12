<?php

namespace Tests\Feature\Projects;

use App\Enums\TeamRole;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Task;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Notifications\Tasks\ClientRequestDeclined;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ClientAccessTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: User, 2: Team}
     */
    private function workspaceWithClient(): array
    {
        $owner = User::factory()->create();
        $team = $owner->currentTeam;
        $client = User::factory()->create();
        $team->members()->attach($client, ['role' => TeamRole::Client->value]);
        $client->switchTeam($team);

        return [$owner, $client, $team];
    }

    public function test_clients_see_visible_projects_but_cannot_edit_them()
    {
        [, $client, $team] = $this->workspaceWithClient();
        $project = Project::factory()->for($team)->create();

        $this->actingAs($client)
            ->get(route('projects.views.show', [$team, $project, $project->views->first()]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canEdit', false)
                ->where('project.canDelete', false)
                ->where('members.0.email', null),
            );

        $task = Task::factory()->for($project)->create(['title' => 'Original']);

        $this->actingAs($client)
            ->patch(route('projects.tasks.update', [$team, $project, $task]), ['title' => 'Changed'])
            ->assertForbidden();
        $this->actingAs($client)
            ->delete(route('projects.tasks.destroy', [$team, $project, $task]))
            ->assertForbidden();
        $this->actingAs($client)
            ->patch(route('projects.views.update', [$team, $project, $project->views->first()]), ['name' => 'Mine'])
            ->assertForbidden();
        $this->actingAs($client)
            ->post(route('projects.store', $team), ['name' => 'Client project'])
            ->assertForbidden();

        $this->assertSame('Original', $task->fresh()->title);
    }

    public function test_projects_hidden_from_clients_are_invisible_to_them()
    {
        [$owner, $client, $team] = $this->workspaceWithClient();
        $visible = Project::factory()->for($team)->create();
        $hidden = Project::factory()->for($team)->create(['hidden_from_clients' => true]);

        $this->actingAs($client)
            ->get(route('projects.show', [$team, $hidden]))
            ->assertForbidden();

        $this->actingAs($client)
            ->get(route('dashboard', $team))
            ->assertInertia(fn (Assert $page) => $page
                ->has('projects', 1)
                ->where('projects.0.id', $visible->id)
                ->has('projectStats', 1),
            );

        $this->actingAs($owner)
            ->get(route('dashboard', $team))
            ->assertInertia(fn (Assert $page) => $page->has('projects', 2));
    }

    public function test_client_tasks_become_requests_that_staff_triage()
    {
        [$owner, $client, $team] = $this->workspaceWithClient();
        $project = Project::factory()->for($team)->create();
        $done = $project->statuses->firstWhere('is_done', true);

        $this->actingAs($client)
            ->post(route('projects.tasks.store', [$team, $project]), [
                'title' => 'Please add a contact form',
                'description' => 'On the about page',
                'status_id' => $done->id,
                'assignee_id' => $owner->id,
            ])
            ->assertRedirect();

        $request = $project->tasks()->firstOrFail();

        $this->assertTrue($request->needs_triage);
        $this->assertSame($project->defaultStatus()->id, $request->status_id);
        $this->assertNull($request->assignee_id);
        $this->assertSame('On the about page', $request->description);

        $this->actingAs($owner)
            ->get(route('projects.views.show', [$team, $project, $project->views->first()]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('tasks', 0)
                ->has('requests', 1)
                ->where('projects.0.requests_count', 1),
            );

        $this->actingAs($client)
            ->post(route('projects.tasks.accept', [$team, $project, $request]))
            ->assertForbidden();

        $this->actingAs($owner)
            ->post(route('projects.tasks.accept', [$team, $project, $request]))
            ->assertRedirect();

        $this->assertFalse($request->fresh()->needs_triage);
    }

    public function test_declined_requests_remain_readable_without_counting_as_pending(): void
    {
        Notification::fake();
        [$owner, $client, $team] = $this->workspaceWithClient();
        $project = Project::factory()->for($team)->create();
        $request = Task::factory()->for($project)->create(['needs_triage' => true, 'created_by' => $client->id]);
        $reason = 'Already covered in the homepage redesign.';
        $url = route('projects.tasks.decline', [$team, $project, $request]);
        $view = route('projects.views.show', [$team, $project, $project->views->first(), 'task' => $request->id]);
        $this->actingAs($client)->post($url)->assertForbidden();
        $this->actingAs($owner)->post($url, ['reason' => str_repeat('a', 2001)])->assertSessionHasErrors('reason');
        $this->post($url, ['reason' => $reason])->assertSessionHasNoErrors();
        $this->post($url)->assertSessionHasErrors('reason');
        $this->assertNotNull($request->refresh()->declined_at);
        $this->assertFalse($request->trashed());
        $this->assertSame($reason, $request->activities()->where('type', 'declined')->sole()->data['reason']);
        Notification::assertSentToTimes($client, ClientRequestDeclined::class, 1);
        Notification::assertSentTo($client, ClientRequestDeclined::class, fn ($notification) => $notification->toArray($client)['url'] === $request->url()
            && in_array($reason, $notification->toMail($client)->introLines, true));

        $this->get(route('dashboard', $team))->assertInertia(fn (Assert $page) => $page
            ->where('projects.0.requests_count', 0)->where('projectStats.0.requestsCount', 0));

        $this->actingAs($client)->get($view)->assertInertia(fn (Assert $page) => $page
            ->where('openTaskId', $request->id)->has('tasks', 0)
            ->where('requests.0.decline_reason', $reason));

        $other = User::factory()->create();
        $team->members()->attach($other, ['role' => TeamRole::Client->value]);
        $this->actingAs($other)->get($view)->assertInertia(fn (Assert $page) => $page
            ->where('openTaskId', null)->has('requests', 0));

        $this->actingAs($owner)->post(route('projects.tasks.accept', [$team, $project, $request]));
        $this->assertNull($request->refresh()->declined_at);
        $this->assertNull($request->decline_reason);
        $this->assertFalse($request->needs_triage);
        $this->post($url)->assertSessionHasErrors('reason');
    }

    public function test_internal_notes_are_hidden_from_clients()
    {
        [$owner, $client, $team] = $this->workspaceWithClient();
        $project = Project::factory()->for($team)->create();
        $task = Task::factory()->for($project)->create();
        $view = $project->views->first();

        $this->actingAs($owner)
            ->post(route('projects.tasks.comments.store', [$team, $project, $task]), ['body' => 'Internal only', 'is_internal' => true]);
        $this->actingAs($client)
            ->post(route('projects.tasks.comments.store', [$team, $project, $task]), ['body' => 'Sneaky', 'is_internal' => true])
            ->assertRedirect();

        $this->assertFalse(Comment::where('body', 'Sneaky')->value('is_internal'));

        $this->actingAs($client)
            ->get(route('projects.views.show', [$team, $project, $view, 'task' => $task->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('openTaskId', $task->id)
                ->has('comments', 1)
                ->where('comments.0.body', 'Sneaky')
                ->where('tasks.0.comments_count', 1),
            );

        $this->actingAs($owner)
            ->get(route('projects.views.show', [$team, $project, $view, 'task' => $task->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('comments', 2)
                ->where('tasks.0.comments_count', 2),
            );
    }

    public function test_only_the_author_can_delete_a_comment()
    {
        [$owner, $client, $team] = $this->workspaceWithClient();
        $project = Project::factory()->for($team)->create();
        $task = Task::factory()->for($project)->create();
        $comment = $task->comments()->create(['user_id' => $client->id, 'body' => 'Hello']);

        $this->actingAs($owner)
            ->delete(route('projects.tasks.comments.destroy', [$team, $project, $task, $comment]))
            ->assertForbidden();

        $this->actingAs($client)
            ->delete(route('projects.tasks.comments.destroy', [$team, $project, $task, $comment]))
            ->assertRedirect();

        $this->assertModelMissing($comment);
    }

    public function test_clients_cannot_open_workspace_settings()
    {
        [, $client, $team] = $this->workspaceWithClient();

        $this->actingAs($client)
            ->get(route('teams.edit', $team))
            ->assertForbidden();
    }

    public function test_invited_people_who_sign_up_join_the_workspace_once_they_verify_their_email()
    {
        $owner = User::factory()->create();
        $team = Team::factory()->create(['name' => 'Client A']);
        $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

        $invitation = TeamInvitation::factory()->create([
            'team_id' => $team->id,
            'email' => 'client@example.com',
            'role' => TeamRole::Client,
            'invited_by' => $owner->id,
        ]);

        $this->post(route('register.store'), [
            'name' => 'Clara Client',
            'email' => 'Client@Example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertRedirect(route('verification.notice'));

        $client = User::where('email', 'client@example.com')->firstOrFail();

        // Signing up with the address proves nothing yet: no workspace of their
        // own, and not in the one that invited them until the email is verified.
        $this->assertNull($client->personalTeam());
        $this->assertFalse($client->belongsToTeam($team));
        $this->assertNull($invitation->fresh()->accepted_at);

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $client->id, 'hash' => sha1($client->email)],
        );

        $this->actingAs($client)->get($verificationUrl)->assertRedirect("/{$team->slug}/dashboard?verified=1");

        $client->refresh();

        $this->assertTrue($client->isCurrentTeam($team));
        $this->assertSame(TeamRole::Client, $client->teamRole($team));
        $this->assertNotNull($invitation->fresh()->accepted_at);
    }

    public function test_clients_only_see_the_requests_they_raised()
    {
        [$owner, $client, $team] = $this->workspaceWithClient();
        $otherClient = User::factory()->create();
        $team->members()->attach($otherClient, ['role' => TeamRole::Client->value]);
        $otherClient->switchTeam($team);

        $project = Project::factory()->for($team)->create();
        $view = $project->views->first();

        $this->actingAs($client)
            ->post(route('projects.tasks.store', [$team, $project]), ['title' => 'Add a contact form'])
            ->assertRedirect();

        $request = $project->tasks()->firstOrFail();

        $this->actingAs($client)
            ->get(route('projects.views.show', [$team, $project, $view, 'task' => $request->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('requests', 1)
                ->where('openTaskId', $request->id),
            );

        $this->actingAs($otherClient)
            ->get(route('projects.views.show', [$team, $project, $view, 'task' => $request->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('requests', 0)
                ->where('openTaskId', null)
                ->has('comments', 0),
            );

        $this->actingAs($otherClient)
            ->post(route('projects.tasks.comments.store', [$team, $project, $request]), ['body' => 'Me too'])
            ->assertForbidden();
        $this->actingAs($otherClient)
            ->post(route('projects.tasks.attachments.store', [$team, $project, $request]), [
                'files' => [UploadedFile::fake()->image('mockup.png')],
            ])
            ->assertForbidden();
        $this->actingAs($otherClient)
            ->getJson(route('search', [$team, 'q' => 'contact']))
            ->assertOk()
            ->assertJsonCount(0, 'tasks');

        $this->actingAs($client)
            ->post(route('projects.tasks.comments.store', [$team, $project, $request]), ['body' => 'Any update?'])
            ->assertRedirect();

        $this->actingAs($owner)
            ->get(route('projects.views.show', [$team, $project, $view, 'task' => $request->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('requests', 1)
                ->where('openTaskId', $request->id)
                ->has('comments', 1),
            );

        // Once the team accepts the request, it is an ordinary task every client can see.
        $this->actingAs($owner)->post(route('projects.tasks.accept', [$team, $project, $request]))->assertRedirect();

        $this->actingAs($otherClient)
            ->get(route('projects.views.show', [$team, $project, $view, 'task' => $request->id]))
            ->assertInertia(fn (Assert $page) => $page->has('tasks', 1)->where('openTaskId', $request->id));
    }

    public function test_a_removed_client_with_no_other_workspace_has_no_current_team()
    {
        [$owner, $client, $team] = $this->workspaceWithClient();
        $client->personalTeam()->forceDelete();

        $this->actingAs($owner)
            ->delete(route('teams.members.destroy', [$team, $client]))
            ->assertRedirect();

        $this->assertNull($client->fresh()->current_team_id);
    }
}
