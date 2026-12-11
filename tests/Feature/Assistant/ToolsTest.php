<?php

namespace Tests\Feature\Assistant;

use App\Assistant\Tools\FindTasks;
use App\Assistant\Tools\GetTask;
use App\Assistant\Tools\ListProjects;
use App\Assistant\Tools\RecentActivity;
use App\Assistant\Tools\SearchText;
use App\Enums\TaskPriority;
use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\Task;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $sam;

    private User $client;

    private Team $team;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['name' => 'Olivia Owner']);
        $this->team = $this->owner->currentTeam;
        $this->sam = User::factory()->create(['name' => 'Sam Taylor']);
        $this->team->members()->attach($this->sam, ['role' => TeamRole::Member->value]);
        $this->client = User::factory()->create(['name' => 'Casey Client']);
        $this->team->members()->attach($this->client, ['role' => TeamRole::Client->value]);
        $this->project = Project::factory()->for($this->team)->create(['name' => 'Website relaunch', 'key' => 'WEB']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function task(array $attributes = [], ?Project $project = null): Task
    {
        return Task::factory()->for($project ?? $this->project)->create([
            'due_date' => null,
            'priority' => null,
            'assignee_id' => null,
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<int, string>
     */
    private function found(array $input, ?User $user = null): array
    {
        return array_column(app(FindTasks::class)->run($user ?? $this->owner, $this->team, $input)['tasks'], 'title');
    }

    public function test_find_tasks_filters_by_assignee_due_date_priority_and_tag()
    {
        $late = $this->task(['title' => 'Late', 'assignee_id' => $this->sam->id, 'due_date' => today()->subDays(2), 'priority' => TaskPriority::Urgent]);
        $this->task(['title' => 'Soon', 'assignee_id' => $this->owner->id, 'due_date' => today()->addDays(3)]);
        $this->task(['title' => 'Someday']);
        $tagged = $this->task(['title' => 'Tagged']);
        $tagged->tags()->attach($this->project->tags()->create(['name' => 'Bug', 'color' => '#ff0000']));

        $this->assertSame(['Late'], $this->found(['due' => 'overdue']));
        $this->assertSame(['Soon'], $this->found(['due' => 'next_7_days']));
        $this->assertSame(['Late'], $this->found(['assignee' => 'sam']));
        $this->assertSame(['Soon'], $this->found(['assignee' => 'me']));
        $this->assertEqualsCanonicalizing(['Someday', 'Tagged'], $this->found(['assignee' => 'none']));
        $this->assertSame(['Late'], $this->found(['priority' => 'urgent']));
        $this->assertSame(['Tagged'], $this->found(['tag' => 'bug']));
        $this->assertSame(['Late', 'Soon'], $this->found(['due_from' => today()->subWeek()->toDateString(), 'due_to' => today()->addWeek()->toDateString()]));

        $row = app(FindTasks::class)->run($this->owner, $this->team, ['due' => 'overdue'])['tasks'][0];
        $this->assertSame('WEB-'.$late->number, $row['key']);
        $this->assertSame('Sam Taylor', $row['assignee']);
        $this->assertSame('Urgent', $row['priority']);
        $this->assertFalse($row['done']);
    }

    public function test_find_tasks_shows_open_tasks_unless_asked_and_leaves_out_requests_and_trash()
    {
        $done = $this->project->statuses()->where('is_done', true)->first();
        $this->task(['title' => 'Open']);
        $this->task(['title' => 'Finished', 'status_id' => $done->id, 'due_date' => today()->subDay()]);
        $this->task(['title' => 'Request', 'needs_triage' => true]);
        $this->task(['title' => 'Binned'])->moveToTrash($this->owner);

        $this->assertSame(['Open'], $this->found([]));
        $this->assertSame(['Finished'], $this->found(['state' => 'done']));
        $this->assertSame(['Finished', 'Open'], $this->found(['state' => 'any']));
        $this->assertSame(['Request'], $this->found(['requests_only' => true]));
        // Finished work is never overdue.
        $this->assertSame([], $this->found(['state' => 'any', 'due' => 'overdue']));
    }

    public function test_find_tasks_stays_inside_the_workspace_and_reports_the_total()
    {
        $elsewhere = Project::factory()->create(['key' => 'WEB']);
        $this->task(['title' => 'Somebody else\'s'], $elsewhere);

        $archived = Project::factory()->for($this->team)->create(['archived_at' => now()]);
        $this->task(['title' => 'Archived'], $archived);

        foreach (range(1, FindTasks::LIMIT + 5) as $number) {
            $this->task(['title' => "Task {$number}"]);
        }

        $result = app(FindTasks::class)->run($this->owner, $this->team, ['project' => 'web']);

        $this->assertSame(FindTasks::LIMIT + 5, $result['total']);
        $this->assertSame(FindTasks::LIMIT, $result['shown']);
        $this->assertNotContains('Somebody else\'s', array_column($result['tasks'], 'title'));
        $this->assertNotContains('Archived', $this->found(['state' => 'any']));
    }

    public function test_find_tasks_explains_names_it_cannot_place()
    {
        try {
            $this->found(['assignee' => 'Zed']);
            $this->fail('An unknown assignee should be refused.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Sam Taylor', $exception->validator->errors()->first('assignee'));
        }

        $this->expectException(ValidationException::class);
        $this->found(['project' => 'Nope']);
    }

    public function test_clients_only_get_what_they_could_open()
    {
        $hidden = Project::factory()->for($this->team)->create(['name' => 'Secret budget', 'key' => 'SEC', 'hidden_from_clients' => true]);
        $secret = $this->task(['title' => 'Secret pricing'], $hidden);

        $task = $this->task(['title' => 'Homepage copy']);
        $task->comments()->create(['user_id' => $this->owner->id, 'body' => 'The client is overpaying', 'is_internal' => true]);
        $task->comments()->create(['user_id' => $this->owner->id, 'body' => 'Copy is ready']);

        $this->task(['title' => 'Their request', 'needs_triage' => true, 'created_by' => $this->owner->id]);
        $this->task(['title' => 'My request', 'needs_triage' => true, 'created_by' => $this->client->id]);

        $this->assertSame(['Homepage copy'], $this->found([], $this->client));
        $this->assertSame(['My request'], $this->found(['requests_only' => true], $this->client));
        $this->assertSame(['WEB'], array_column(app(ListProjects::class)->run($this->client, $this->team, [])['projects'], 'key'));
        $this->assertSame([], app(SearchText::class)->run($this->client, $this->team, ['phrase' => 'secret'])['tasks']);

        $comments = app(GetTask::class)->run($this->client, $this->team, ['key' => 'WEB-'.$task->number])['comments'];
        $this->assertSame(['Copy is ready'], array_column($comments, 'text'));

        $changes = app(RecentActivity::class)->run($this->client, $this->team, [])['changes'];
        $this->assertNotContains('Secret pricing', array_column($changes, 'title'));
        $this->assertNotContains('Their request', array_column($changes, 'title'));

        $this->expectException(ValidationException::class);
        app(GetTask::class)->run($this->client, $this->team, ['key' => 'SEC-'.$secret->number]);
    }

    public function test_get_task_gathers_the_whole_task()
    {
        $task = $this->task(['title' => 'Fix the footer', 'description' => 'It overlaps on mobile.', 'assignee_id' => $this->sam->id]);
        $task->subtasks()->create(['title' => 'Check Safari', 'position' => 1]);
        $task->comments()->create(['user_id' => $this->sam->id, 'body' => 'Asked @[Olivia Owner](user:'.$this->owner->id.') for the designs']);
        $blocker = $this->task(['title' => 'Agree the design']);
        $task->dependencies()->create(['predecessor_id' => $blocker->id, 'type' => 'finish_to_start', 'lag_days' => 0]);

        $result = app(GetTask::class)->run($this->owner, $this->team, ['key' => 'web-'.$task->number]);

        $this->assertSame('Fix the footer', $result['title']);
        $this->assertSame('It overlaps on mobile.', $result['description']);
        $this->assertSame('Sam Taylor', $result['assignee']);
        $this->assertSame('Check Safari', $result['subtasks'][0]['title']);
        $this->assertSame('Asked @Olivia Owner for the designs', $result['comments'][0]['text']);
        $this->assertSame('WEB-'.$blocker->number, $result['waiting_on'][0]['key']);
        $this->assertSame('created', $result['history'][0]['what']);

        $blocking = app(GetTask::class)->run($this->owner, $this->team, ['key' => 'WEB-'.$blocker->number])['blocking'];
        $this->assertSame('WEB-'.$task->number, $blocking[0]['key']);
    }

    public function test_list_projects_counts_each_projects_work()
    {
        $done = $this->project->statuses()->where('is_done', true)->first();
        $this->task(['due_date' => today()->subDay()]);
        $this->task(['assignee_id' => $this->sam->id]);
        $this->task(['status_id' => $done->id]);
        $this->task(['needs_triage' => true]);

        $project = app(ListProjects::class)->run($this->owner, $this->team, [])['projects'][0];

        $this->assertSame('WEB', $project['key']);
        $this->assertSame(2, $project['open_tasks']);
        $this->assertSame(1, $project['done_tasks']);
        $this->assertSame(1, $project['overdue_tasks']);
        $this->assertSame(1, $project['unassigned_open_tasks']);
        $this->assertSame(1, $project['requests_awaiting_triage']);
        $this->assertContains('In progress', $project['statuses']);
    }

    public function test_recent_activity_lists_changes_newest_first()
    {
        $this->actingAs($this->sam);
        $task = $this->task(['title' => 'Write the brief']);
        $task->update(['assignee_id' => $this->sam->id]);

        $old = $this->task(['title' => 'Ancient']);
        $old->activities()->update(['created_at' => now()->subDays(20)]);

        $changes = app(RecentActivity::class)->run($this->owner, $this->team, ['days' => 7])['changes'];

        $this->assertSame(['assigned', 'created'], array_column($changes, 'what'));
        $this->assertSame('WEB-'.$task->number, $changes[0]['task']);
        $this->assertSame('Sam Taylor', $changes[0]['by']);
        $this->assertCount(3, app(RecentActivity::class)->run($this->owner, $this->team, ['days' => 30])['changes']);
    }
}
