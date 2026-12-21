<?php

namespace Tests\Feature\Projects;

use App\Enums\TeamRole;
use App\Enums\ViewType;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ViewAndStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_views_can_be_added_renamed_and_configured()
    {
        $user = User::factory()->create();
        $team = $user->currentTeam;
        $project = Project::factory()->for($team)->create();

        $this->actingAs($user)
            ->post(route('projects.views.store', [$team, $project]), ['type' => 'table'])
            ->assertRedirect();

        $view = $project->views()->get()->last();
        $this->assertSame('Table', $view->name);

        $this->actingAs($user)
            ->patch(route('projects.views.update', [$team, $project, $view]), [
                'name' => 'Due soon',
                'settings' => [
                    'sort' => ['column' => 'due_date', 'direction' => 'asc'],
                    'columns' => ['status', 'due_date'],
                ],
            ])
            ->assertRedirect();

        $view->refresh();

        $this->assertSame('Due soon', $view->name);
        $this->assertSame(['column' => 'due_date', 'direction' => 'asc'], $view->settings['sort']);
        $this->assertSame(['status', 'due_date'], $view->settings['columns']);
        $this->assertTrue($view->settings['show_closed']);
    }

    public function test_invalid_view_settings_are_rejected()
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user->currentTeam)->create();

        $this->actingAs($user)
            ->patch(route('projects.views.update', [$user->currentTeam, $project, $project->views->first()]), [
                'settings' => ['group_by' => 'colour', 'columns' => ['password']],
            ])
            ->assertSessionHasErrors(['settings.group_by', 'settings.columns.0']);
    }

    public function test_a_table_can_be_grouped_and_ungrouped_but_a_list_is_always_grouped()
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user->currentTeam)->create();
        $table = $project->views()->create(['name' => 'Table', 'type' => ViewType::Table, 'position' => 9]);
        $list = $project->views()->create(['name' => 'List', 'type' => ViewType::List, 'position' => 10]);
        $save = fn ($view, string $groupBy) => $this->actingAs($user)
            ->patch(route('projects.views.update', [$user->currentTeam, $project, $view]), ['settings' => ['group_by' => $groupBy]]);

        foreach (['status', 'priority', 'assignee', 'none'] as $groupBy) {
            $save($table, $groupBy)->assertSessionHasNoErrors();
            $this->assertSame($groupBy, $table->refresh()->settings['group_by']);
        }

        // The table's other settings are kept.
        $this->assertSame(['status', 'assignee', 'priority', 'due_date'], $table->settings['columns']);

        $save($list, 'none')->assertSessionHasErrors('settings.group_by');
    }

    public function test_a_view_saves_its_filters()
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user->currentTeam)->create();
        $view = $project->views->first();

        $filters = ['assignees' => [$user->id, 0], 'priorities' => [1, 0], 'tags' => [7], 'due' => 'overdue'];

        $this->actingAs($user)
            ->patch(route('projects.views.update', [$user->currentTeam, $project, $view]), ['settings' => ['filters' => $filters]])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame($filters, $view->refresh()->settings['filters']);

        $this->actingAs($user)
            ->get(route('projects.views.show', [$user->currentTeam, $project, $view]))
            ->assertInertia(fn ($page) => $page->where('view.settings.filters.due', 'overdue'));
    }

    public function test_saving_filters_replaces_the_old_ones_and_keeps_other_settings()
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user->currentTeam)->create();
        $view = $project->views->first();
        $view->update(['settings' => ['show_closed' => true, 'filters' => ['priorities' => [1], 'due' => 'today']]]);

        $this->actingAs($user)
            ->patch(route('projects.views.update', [$user->currentTeam, $project, $view]), [
                'settings' => ['filters' => ['assignees' => [$user->id], 'due' => null]],
            ])
            ->assertSessionHasNoErrors();

        $settings = $view->refresh()->settings;

        $this->assertSame(['assignees' => [$user->id], 'due' => null], $settings['filters']);
        $this->assertTrue($settings['show_closed']);
    }

    public function test_invalid_filters_are_rejected()
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user->currentTeam)->create();

        $this->actingAs($user)
            ->patch(route('projects.views.update', [$user->currentTeam, $project, $project->views->first()]), [
                'settings' => ['filters' => [
                    'assignees' => ['everyone'],
                    'priorities' => [9],
                    'tags' => [0],
                    'due' => 'someday',
                    'status' => [1],
                ]],
            ])
            ->assertSessionHasErrors([
                'settings.filters',
                'settings.filters.assignees.0',
                'settings.filters.priorities.0',
                'settings.filters.tags.0',
                'settings.filters.due',
            ]);
    }

    public function test_clients_cannot_save_filters_to_a_view()
    {
        $owner = User::factory()->create();
        $client = User::factory()->create();
        $owner->currentTeam->members()->attach($client, ['role' => TeamRole::Client->value]);
        $project = Project::factory()->for($owner->currentTeam)->create();

        $this->actingAs($client)
            ->patch(route('projects.views.update', [$owner->currentTeam, $project, $project->views->first()]), [
                'settings' => ['filters' => ['due' => 'today']],
            ])
            ->assertForbidden();
    }

    public function test_the_last_view_cannot_be_deleted()
    {
        $user = User::factory()->create();
        $team = $user->currentTeam;
        $project = Project::factory()->for($team)->create();
        $list = $project->views()->sole();
        $table = $project->views()->create(['name' => 'Table', 'type' => ViewType::Table, 'position' => 1]);

        $this->actingAs($user)
            ->delete(route('projects.views.destroy', [$team, $project, $table]))
            ->assertRedirect(route('projects.views.show', [$team, $project, $list]));

        $this->actingAs($user)->delete(route('projects.views.destroy', [$team, $project, $list]));

        $this->assertModelExists($list);
    }

    public function test_statuses_can_be_renamed_reordered_added_and_removed()
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user->currentTeam)->create();
        [$todo, $progress, $review, $done] = $project->statuses;
        $reviewTask = Task::factory()->for($project)->create(['status_id' => $review->id]);

        $this->actingAs($user)
            ->put(route('projects.statuses.update', [$user->currentTeam, $project]), [
                'statuses' => [
                    ['id' => $progress->id, 'name' => 'Doing', 'color' => '#3b82f6', 'is_done' => false],
                    ['id' => $todo->id, 'name' => 'Backlog', 'color' => '#87909e', 'is_done' => false],
                    ['id' => null, 'name' => 'Blocked', 'color' => '#ef4444', 'is_done' => false],
                    ['id' => $done->id, 'name' => 'Done', 'color' => '#22c55e', 'is_done' => true],
                ],
            ])
            ->assertRedirect();

        $this->assertSame(['Doing', 'Backlog', 'Blocked', 'Done'], $project->statuses()->pluck('name')->all());
        $this->assertModelMissing($review);
        $this->assertSame($progress->id, $reviewTask->fresh()->status_id);
    }

    public function test_flipping_a_status_to_done_completes_its_tasks()
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user->currentTeam)->create();
        $statuses = $project->statuses;
        $task = Task::factory()->for($project)->create(['status_id' => $statuses[2]->id]);

        $this->actingAs($user)
            ->put(route('projects.statuses.update', [$user->currentTeam, $project]), [
                'statuses' => $statuses->map(fn ($status, $index) => [
                    ...$status->only(['id', 'name', 'color']),
                    'is_done' => $index >= 2,
                ])->all(),
            ]);

        $this->assertNotNull($task->fresh()->completed_at);
    }
}
