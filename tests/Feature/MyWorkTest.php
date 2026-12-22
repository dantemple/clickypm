<?php

namespace Tests\Feature;

use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MyWorkTest extends TestCase
{
    use RefreshDatabase;

    public function test_assignments_include_independently_assigned_subtasks_and_open_the_parent_panel(): void
    {
        $me = User::factory()->create();
        $team = $me->currentTeam;
        $first = Project::factory()->for($team)->create();
        $second = Project::factory()->for($team)->create();
        $mine = Task::factory()->for($first)->create(['assignee_id' => $me->id]);
        $parent = Task::factory()->for($second)->create(['assignee_id' => null]);
        $sub = $parent->subtasks()->create(['title' => 'Proofread', 'assignee_id' => $me->id, 'due_date' => '2027-02-03']);
        $mine->subtasks()->create(['title' => 'Unassigned']);
        $this->actingAs($me)->get(route('myWork', [$team, 'task' => $parent->id]))
            ->assertInertia(fn ($page) => $page->component('my-work')->has('work.items', 2)
                ->where('work.items.0.id', $mine->id)->where('work.items.1.subtask_id', $sub->id)
                ->where('work.items.1.due_date', '2027-02-03')->where('work.items.1.parent', $parent->title)
                ->where('panel.project.id', $second->id)->where('panel.openTaskId', $parent->id)
                ->where('panel.subtasks.0.id', $sub->id)->has('panel.tasks', 1));
        $this->get(route('dashboard', $team))->assertInertia(fn ($page) => $page->where('myTaskStats.subtaskCount', 1));
        $this->patch(route('projects.tasks.subtasks.update', [$team, $second, $parent, $sub]), ['completed' => true])->assertRedirect();
        $this->get(route('myWork', $team))->assertInertia(fn ($page) => $page->has('work.items', 1));
        $this->get(route('myWork', [$team, 'completed' => 1]))->assertInertia(fn ($page) => $page->has('work.items', 1)->where('work.items.0.subtask_id', $sub->id));
    }

    public function test_assignments_exclude_requests_closed_parents_inactive_projects_and_other_workspaces(): void
    {
        $me = User::factory()->create();
        $team = $me->currentTeam;
        $other = User::factory()->create();
        $project = Project::factory()->for($team)->create();
        $archived = Project::factory()->for($team)->create(['archived_at' => now()]);
        $foreign = Project::factory()->for($other->currentTeam)->create();
        $done = $project->statuses()->where('is_done', true)->firstOrFail();
        foreach ([$archived, $foreign, $project, $project, $project] as $i => $p) {
            $task = Task::factory()->for($p)->create(['assignee_id' => $me->id, 'needs_triage' => $i === 2]);
            $task->subtasks()->create(['title' => 'A', 'assignee_id' => $me->id]);
            if ($i === 3) {
                $task->delete();
            }
            if ($i === 4) {
                $task->update(['status_id' => $done->id]);
            }
        }
        $this->actingAs($me)->get(route('myWork', [$team, 'task' => $foreign->tasks()->first()->id]))
            ->assertInertia(fn ($page) => $page->has('work.items', 0)->where('panel', null));
        $this->get(route('myWork', [$team, 'completed' => 1]))->assertInertia(fn ($page) => $page->has('work.items', 1));
        $team->members()->attach($other, ['role' => TeamRole::Client->value]);
        $this->actingAs($other)->get(route('myWork', $team))->assertForbidden();
    }
}
