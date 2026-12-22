<?php

namespace Tests\Feature\Assistant;

use App\Assistant\Tools\ProjectMetrics;
use App\Assistant\Tools\TaskRisks;
use App\Assistant\Tools\TeamWorkload;
use App\Enums\TaskPriority;
use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskDependency;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ReportingTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Team $team;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-31 12:00:00');
        $this->owner = User::factory()->create(['name' => 'Olivia']);
        $this->team = $this->owner->currentTeam;
        $this->project = Project::factory()->for($this->team)->create(['key' => 'WEB', 'name' => 'Website']);
    }

    /** @param array<string,mixed> $attributes */
    private function task(array $attributes = []): Task
    {
        return Task::factory()->for($this->project)->create(['due_date' => null, 'priority' => null, ...$attributes]);
    }

    public function test_periods_compare_calendar_boundaries_and_only_the_latest_completion(): void
    {
        $done = $this->project->statuses()->where('is_done', true)->firstOrFail()->id;
        $this->travelTo('2026-01-31 23:59:59');
        $this->task(['status_id' => $done]);
        $this->travelTo('2026-02-01 00:00:00');
        $this->task(['status_id' => $done]);
        $this->travelTo('2026-02-28 23:59:59');
        $this->task(['status_id' => $done]);
        $reopened = $this->task(['status_id' => $done]);
        $this->travelTo('2026-03-31 12:00:00');
        $reopened->update(['status_id' => $this->project->defaultStatus()->id]);
        $this->task(['status_id' => $done]);
        $tool = app(ProjectMetrics::class);
        $report = $tool->run($this->owner, $this->team, ['period' => 'last_month', 'project' => 'web']);
        $this->assertSame(['2026-02-01', '2026-02-28'], $report['period']);
        $this->assertSame(['2026-01-01', '2026-01-31'], $report['previous_period']);
        $this->assertSame(['created' => 3, 'completed' => 2], $report['totals']['period']);
        $this->assertSame(100.0, $report['totals']['completion_change_percent']);
        $this->assertSame(80.0, $report['totals']['now']['percent_done']);
        $this->assertSame(1, $report['totals']['now']['open']);
        $this->assertSame(['2026-02-01', '2026-02-28'], $tool->run($this->owner, $this->team, ['period' => 'this_month'])['previous_period']);
        $weekly = $tool->run($this->owner, $this->team, []);
        $this->assertSame(['2026-03-30', '2026-03-31'], $weekly['period']);
        $this->assertSame(['2026-03-23', '2026-03-24'], $weekly['previous_period']);
        $this->assertNull($weekly['totals']['completion_change_percent']);
        $this->assertSame(['2026-03-23', '2026-03-29'], $tool->run($this->owner, $this->team, ['period' => 'last_week'])['period']);
        $custom = $tool->run($this->owner, $this->team, ['from' => '2026-02-28', 'to' => '2026-03-01']);
        $this->assertSame(['2026-02-26', '2026-02-27'], $custom['previous_period']);
        $this->assertSame(1, $custom['totals']['period']['completed']);
    }

    public function test_totals_ignore_example_limits_and_exclude_other_workspaces_requests_archived_and_deleted_work(): void
    {
        Task::factory(55)->for($this->project)->create(['due_date' => today()->subDay()]);
        $this->task(['needs_triage' => true, 'due_date' => today()->subDay()]);
        $this->task(['due_date' => today()->subDay()])->delete();
        $this->task(['due_date' => today()]);
        $archived = Project::factory()->for($this->team)->create(['archived_at' => now()]);
        Task::factory()->for($archived)->create(['due_date' => today()->subDay()]);
        Task::factory()->create(['due_date' => today()->subDay()]);
        $metrics = app(ProjectMetrics::class)->run($this->owner, $this->team, []);
        $this->assertSame(56, $metrics['totals']['now']['total']);
        $this->assertSame(55, $metrics['totals']['now']['overdue']);
        $risks = app(TaskRisks::class)->run($this->owner, $this->team, ['risk' => 'overdue']);
        $this->assertSame(['WEB' => 55], $risks['by_project']);
        $this->assertSame(55, $risks['total']);
        $this->assertCount(TaskRisks::LIMIT, $risks['tasks']);
        $this->assertSame(56, app(TeamWorkload::class)->run($this->owner, $this->team, [])['totals']['tasks']['open']);
    }

    public function test_workload_distinguishes_assignment_types_and_preserves_zero_counts(): void
    {
        $member = User::factory()->create(['name' => 'Sam']);
        $this->team->members()->attach($member, ['role' => TeamRole::Member->value]);
        $task = $this->task(['assignee_id' => $this->owner->id, 'priority' => TaskPriority::Urgent, 'due_date' => today()->addDays(6)]);
        $this->task(['assignee_id' => $this->owner->id, 'due_date' => today()->addDays(7)]);
        $this->task();
        $task->subtasks()->create(['title' => 'Write', 'assignee_id' => $member->id, 'due_date' => today()->subDay()]);
        $task->subtasks()->create(['title' => 'Done', 'completed_at' => now()]);
        $report = app(TeamWorkload::class)->run($member, $this->team, ['project' => 'Website']);
        $rows = array_column($report['assignments'], null, 'name');
        $this->assertSame(0, $rows['Sam']['tasks']['open']);
        $this->assertSame(1, $rows['Sam']['subtasks']['overdue']);
        $this->assertSame(1, $rows['Olivia']['tasks']['urgent']);
        $this->assertSame(1, $rows['Olivia']['tasks']['due_next_7_days']);
        $this->assertSame(1, $rows['Unassigned']['tasks']['undated']);
        $this->assertSame(1, $report['totals']['subtasks']['open']);
        $this->assertSame(2, app(ProjectMetrics::class)->run($this->owner, $this->team, ['assignee' => 'me'])['totals']['now']['open']);
    }

    public function test_stalled_tasks_consider_related_activity_and_planned_start_dates(): void
    {
        $this->travelTo('2026-03-01 12:00:00');
        $this->task(['title' => 'Quiet']);
        $commented = $this->task();
        $changed = $this->task();
        $this->task(['start_date' => '2026-04-01']);
        $this->travelTo('2026-03-31 12:00:00');
        $commented->comments()->create(['user_id' => $this->owner->id, 'body' => 'Still working']);
        $changed->subtasks()->create(['title' => 'New']);
        $report = app(TaskRisks::class)->run($this->owner, $this->team, ['risk' => 'stalled']);
        $this->assertSame(1, $report['total']);
        $this->assertSame('Quiet', $report['tasks'][0]['title']);
        $this->assertSame('2026-03-01 12:00:00', $report['tasks'][0]['last_activity_utc']);
        $this->assertSame(0, app(TaskRisks::class)->run($this->owner, $this->team, ['risk' => 'stalled', 'days' => 31])['total']);
    }

    public function test_blockers_require_gantt_and_only_unfinished_predecessors_count(): void
    {
        $tool = app(TaskRisks::class);
        $input = ['risk' => 'blocked', 'assignee' => 'me'];
        $this->assertArrayHasKey('unavailable', $tool->run($this->owner, $this->team, $input));
        $this->team->update(['features' => ['gantt' => true]]);
        $successor = $this->task(['assignee_id' => $this->owner->id]);
        $first = $this->task();
        $second = $this->task();
        foreach ([$first, $second] as $task) {
            TaskDependency::create(['predecessor_id' => $task->id, 'successor_id' => $successor->id, 'type' => 'finish_to_start', 'lag_days' => 0]);
        }
        $report = $tool->run($this->owner, $this->team, $input);
        $this->assertSame(1, $report['total']);
        $this->assertCount(2, $report['tasks'][0]['blocked_by']);
        $first->delete();
        $second->update(['status_id' => $this->project->statuses()->where('is_done', true)->firstOrFail()->id]);
        $this->assertSame(0, $tool->run($this->owner, $this->team, $input)['total']);
    }

    public function test_clients_cannot_request_staff_reports(): void
    {
        $client = User::factory()->create();
        $this->team->members()->attach($client, ['role' => TeamRole::Client->value]);
        $this->expectException(ValidationException::class);
        app(TeamWorkload::class)->run($client, $this->team, []);
    }

    public function test_invalid_periods_are_rejected(): void
    {
        $this->expectException(ValidationException::class);
        app(ProjectMetrics::class)->run($this->owner, $this->team, ['from' => '2026-03-12', 'to' => '2026-03-05']);
    }
}
