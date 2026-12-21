<?php

namespace Tests\Feature\Projects;

use App\Enums\TaskPriority;
use App\Enums\TeamRole;
use App\Http\Requests\Tasks\BulkTaskRequest;
use App\Models\Project;
use App\Models\Task;
use App\Models\Team;
use App\Models\User;
use App\Notifications\Tasks\TaskAssigned;
use App\Notifications\Tasks\TasksAssigned;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class BulkTaskTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Team $team;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->owner = User::factory()->create(['name' => 'Dan']);
        $this->team = $this->owner->currentTeam;
        $this->project = Project::factory()->for($this->team)->create();
    }

    private function member(TeamRole $role): User
    {
        $user = User::factory()->create();
        $this->team->members()->attach($user, ['role' => $role->value]);

        return $user;
    }

    private function url(string $action): string
    {
        return route("projects.tasks.bulk.{$action}", [$this->team, $this->project]);
    }

    public function test_a_status_change_completes_each_task_and_records_its_history()
    {
        [$a, $b, $other] = Task::factory(3)->for($this->project)->create();
        $done = $this->project->statuses->firstWhere('is_done', true);

        $this->actingAs($this->owner)
            ->patch($this->url('update'), ['ids' => [$a->id, $b->id], 'status_id' => $done->id])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        foreach ([$a, $b] as $task) {
            $task->refresh();
            $this->assertSame($done->id, $task->status_id);
            $this->assertNotNull($task->completed_at);
            $this->assertTrue($task->activities()->where('type', 'status')->exists());
        }

        $this->assertNull($other->refresh()->completed_at);
    }

    public function test_priority_can_be_set_and_cleared()
    {
        $tasks = Task::factory(2)->for($this->project)->create();
        $ids = $tasks->modelKeys();

        $this->actingAs($this->owner)->patch($this->url('update'), ['ids' => $ids, 'priority' => TaskPriority::High->value]);
        $this->assertSame(2, $this->project->tasks()->where('priority', TaskPriority::High)->count());

        $this->actingAs($this->owner)->patch($this->url('update'), ['ids' => $ids, 'priority' => null]);
        $this->assertSame(2, $this->project->tasks()->whereNull('priority')->count());
    }

    public function test_someone_given_several_tasks_is_told_once()
    {
        $member = $this->member(TeamRole::Member);
        $tasks = Task::factory(3)->for($this->project)->create(['assignee_id' => null]);
        $tasks[0]->update(['assignee_id' => $member->id]);

        $this->actingAs($this->owner)
            ->patch($this->url('update'), ['ids' => $tasks->modelKeys(), 'assignee_id' => $member->id]);

        $this->assertSame(3, $this->project->tasks()->where('assignee_id', $member->id)->count());
        Notification::assertSentToTimes($member, TasksAssigned::class, 1);
        Notification::assertNotSentTo($member, TaskAssigned::class);
        Notification::assertSentTo($member, function (TasksAssigned $notification) use ($member, $tasks) {
            $data = $notification->toArray($member);
            $mail = $notification->toMail($member)->render();

            // The task they already had isn't news.
            return $notification->tasks->modelKeys() === [$tasks[1]->id, $tasks[2]->id]
                && $data['message'] === 'Dan assigned you 2 tasks'
                && $data['url'] === route('projects.show', [$this->team, $this->project])
                && str_contains((string) $mail, $tasks[2]->url());
        });
    }

    public function test_someone_given_one_task_gets_the_usual_message()
    {
        $member = $this->member(TeamRole::Member);
        $task = Task::factory()->for($this->project)->create(['assignee_id' => null]);

        $this->actingAs($this->owner)
            ->patch($this->url('update'), ['ids' => [$task->id], 'assignee_id' => $member->id]);

        Notification::assertSentToTimes($member, TaskAssigned::class, 1);
        Notification::assertNotSentTo($member, TasksAssigned::class);
    }

    public function test_tasks_can_be_trashed_and_brought_back_together()
    {
        $tasks = Task::factory(2)->for($this->project)->create();
        $kept = Task::factory()->for($this->project)->create();

        $this->actingAs($this->owner)->delete($this->url('destroy'), ['ids' => $tasks->modelKeys()])->assertRedirect();

        $this->assertSame([$kept->id], $this->project->tasks()->pluck('id')->all());
        $this->assertSame($this->owner->id, Task::onlyTrashed()->firstOrFail()->deleted_by);

        $this->actingAs($this->owner)->post($this->url('restore'), ['ids' => $tasks->modelKeys()])->assertRedirect();

        $this->assertSame(3, $this->project->tasks()->count());
    }

    public function test_other_projects_tasks_and_untriaged_requests_are_left_alone()
    {
        $task = Task::factory()->for($this->project)->create(['priority' => null]);
        $request = Task::factory()->for($this->project)->create(['priority' => null, 'needs_triage' => true]);
        $elsewhere = Task::factory()->for(Project::factory()->for($this->team)->create())->create(['priority' => null]);
        $trashedElsewhere = Task::factory()->for($elsewhere->project)->create();
        $trashedElsewhere->delete();
        $ids = [$task->id, $request->id, $elsewhere->id, $trashedElsewhere->id];

        $this->actingAs($this->owner)->patch($this->url('update'), ['ids' => $ids, 'priority' => TaskPriority::High->value]);
        $this->actingAs($this->owner)->delete($this->url('destroy'), ['ids' => $ids]);
        $this->actingAs($this->owner)->post($this->url('restore'), ['ids' => [$trashedElsewhere->id]]);

        $this->assertSame(TaskPriority::High, $task->refresh()->priority);
        $this->assertSoftDeleted($task);

        foreach ([$request, $elsewhere] as $untouched) {
            $this->assertNull($untouched->refresh()->priority);
            $this->assertNotSoftDeleted($untouched);
        }

        $this->assertSoftDeleted($trashedElsewhere);
    }

    public function test_values_must_belong_to_the_project_and_workspace()
    {
        $task = Task::factory()->for($this->project)->create();
        $otherStatus = Project::factory()->for($this->team)->create()->statuses->first();

        $this->actingAs($this->owner)
            ->patch($this->url('update'), [
                'ids' => [$task->id],
                'status_id' => $otherStatus->id,
                'assignee_id' => User::factory()->create()->id,
                'priority' => 99,
            ])
            ->assertSessionHasErrors(['status_id', 'assignee_id', 'priority']);

        $this->actingAs($this->owner)->patch($this->url('update'), ['ids' => []])->assertSessionHasErrors('ids');
        $this->actingAs($this->owner)
            ->delete($this->url('destroy'), ['ids' => range(1, BulkTaskRequest::MAX_TASKS + 1)])
            ->assertSessionHasErrors('ids');
    }

    public function test_clients_and_outsiders_cannot_change_tasks_in_bulk()
    {
        $task = Task::factory()->for($this->project)->create(['priority' => null]);
        $trashed = Task::factory()->for($this->project)->create();
        $trashed->delete();

        foreach ([$this->member(TeamRole::Client), User::factory()->create()] as $user) {
            $this->actingAs($user)->patch($this->url('update'), ['ids' => [$task->id], 'priority' => 1])->assertForbidden();
            $this->actingAs($user)->delete($this->url('destroy'), ['ids' => [$task->id]])->assertForbidden();
            $this->actingAs($user)->post($this->url('restore'), ['ids' => [$trashed->id]])->assertForbidden();
        }

        $this->assertNull($task->refresh()->priority);
        $this->assertSoftDeleted($trashed);
    }
}
