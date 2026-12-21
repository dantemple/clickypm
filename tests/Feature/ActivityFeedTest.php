<?php

namespace Tests\Feature;

use App\Enums\ActivityFilter;
use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\Task;
use App\Models\Team;
use App\Models\User;
use App\Support\ActivityFeed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ActivityFeedTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Team $team;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->travelTo('2026-12-01 09:00:00');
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

    private function task(array $attributes = [], ?Project $project = null): Task
    {
        return Task::factory()->for($project ?? $this->project)->create($attributes);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function props(array $query = []): array
    {
        return $this->actingAs($this->owner)
            ->get(route('activity', ['current_team' => $this->team, ...$query]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('activity'))
            ->inertiaProps();
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<int, array<string, mixed>>
     */
    private function feed(array $query = []): array
    {
        return $this->props($query)['feed']['data'];
    }

    public function test_it_merges_history_and_comments_newest_first()
    {
        $task = $this->task(['title' => 'Homepage']);
        $this->travel(10)->minutes();
        $comment = $task->comments()->create(['user_id' => $this->owner->id, 'body' => 'Ask @[Sam](user:9) first', 'is_internal' => true]);
        $this->travel(10)->minutes();
        $this->actingAs($this->owner);
        $task->update(['status_id' => $this->project->statuses->firstWhere('name', 'Review')->id]);

        $feed = $this->feed();

        $this->assertSame(['status', 'comment', 'created'], array_column($feed, 'type'));
        $this->assertSame('Review', $feed[0]['data']['to']['name']);
        $this->assertSame('Dan', $feed[0]['user']['name']);
        $this->assertSame(['id' => $comment->id, 'excerpt' => 'Ask @Sam first', 'isInternal' => true], $feed[1]['comment']);
        $this->assertSame('Homepage', $feed[2]['tasks'][0]['title']);
        $this->assertSame($feed[0]['id'], $this->props()['newestActivity']);
    }

    public function test_small_edits_stay_out_of_the_feed()
    {
        $task = $this->task();
        $task->update(['title' => 'Renamed', 'description' => 'New', 'progress' => 50]);
        $task->subtasks()->create(['title' => 'Step', 'position' => 1]);

        $this->assertSame(['created'], array_column($this->feed(), 'type'));
    }

    public function test_a_bulk_change_is_one_entry()
    {
        $tasks = Task::factory(7)->for($this->project)->create();
        $this->travel(1)->hours();
        $review = $this->project->statuses->firstWhere('name', 'Review');

        $this->actingAs($this->owner)->patch(route('projects.tasks.bulk.update', [$this->team, $this->project]), [
            'ids' => $tasks->modelKeys(),
            'status_id' => $review->id,
        ]);

        $feed = $this->feed(['type' => 'status']);

        $this->assertCount(1, $feed);
        $this->assertSame(7, $feed[0]['tasksCount']);
        $this->assertCount(5, $feed[0]['tasks']);
    }

    public function test_changes_are_only_grouped_when_they_match()
    {
        $other = $this->member(TeamRole::Member);
        $elsewhere = Project::factory()->for($this->team)->create();
        [$a, $b, $c, $d, $e] = [$this->task(), $this->task(), $this->task(), $this->task(), $this->task([], $elsewhere)];
        [$review, $progress] = [$this->project->statuses->firstWhere('name', 'Review'), $this->project->statuses->firstWhere('name', 'In progress')];

        $this->travel(1)->hours();
        $this->actingAs($this->owner);
        $a->update(['status_id' => $review->id]);
        $b->update(['status_id' => $progress->id]); // another status
        $this->actingAs($other);
        $c->update(['status_id' => $progress->id]); // another person
        $e->update(['status_id' => $elsewhere->statuses->firstWhere('name', 'In progress')->id]); // another project
        $this->travel(6)->minutes();
        $d->update(['status_id' => $progress->id]); // too much later

        $this->assertSame([1, 1, 1, 1, 1], array_column($this->feed(['type' => 'status']), 'tasksCount'));
    }

    public function test_pages_follow_on_without_gaps_or_repeats_even_within_one_second()
    {
        // Everything shares a timestamp, and comments never group.
        $task = $this->task();
        $count = ActivityFeed::PER_PAGE * 2 + 5;

        foreach (range(1, $count) as $number) {
            $task->comments()->create(['user_id' => $this->owner->id, 'body' => "Comment {$number}"]);
        }

        $seen = [];
        $cursor = null;
        $feed = new ActivityFeed([$this->project->id], ActivityFilter::cases());

        do {
            ['data' => $entries, 'next' => $cursor] = $feed->page($cursor);
            $this->assertLessThanOrEqual(ActivityFeed::PER_PAGE, count($entries));
            array_push($seen, ...array_column($entries, 'id'));
        } while ($cursor);

        $this->assertCount($count + 1, $seen);
        $this->assertSame($seen, array_unique($seen));
    }

    public function test_a_group_bigger_than_a_batch_is_still_one_entry()
    {
        $this->task(['title' => 'Older']);
        $this->travel(1)->hours();
        Task::factory(250)->for($this->project)->create();

        $feed = $this->feed();

        $this->assertSame([250, 1], array_column($feed, 'tasksCount'));
    }

    public function test_scrolling_loads_the_next_page()
    {
        $task = $this->task();

        foreach (range(1, ActivityFeed::PER_PAGE) as $minute) {
            $this->travel(1)->minutes();
            $task->comments()->create(['user_id' => $this->owner->id, 'body' => 'Hi']);
        }

        $first = $this->actingAs($this->owner)->get(route('activity', $this->team));
        $next = $first->viewData('page')['scrollProps']['feed']['nextPage'];
        $this->assertNotNull($next);

        $this->assertSame(['created'], array_column($this->feed(['cursor' => $next]), 'type'));
        // A made-up cursor starts from the top instead of failing.
        $this->assertCount(ActivityFeed::PER_PAGE, $this->feed(['cursor' => 'nonsense']));
    }

    public function test_it_can_be_filtered()
    {
        $member = $this->member(TeamRole::Member);
        $other = Project::factory()->for($this->team)->create();
        $here = $this->task();
        $there = $this->task([], $other);
        $here->comments()->create(['user_id' => $member->id, 'body' => 'Mine']);
        $there->comments()->create(['user_id' => $this->owner->id, 'body' => 'Theirs']);

        $this->assertSame(['Mine'], array_column(array_column($this->feed(['user' => $member->id]), 'comment'), 'excerpt'));
        $this->assertSame([$other->id], array_values(array_unique(array_column(array_column($this->feed(['project' => $other->id]), 'project'), 'id'))));
        $this->assertSame(['comment', 'comment'], array_column($this->feed(['type' => 'comments']), 'type'));
        $this->assertSame(['created', 'created'], array_column($this->feed(['type' => 'tasks']), 'type'));
        $this->assertCount(4, $this->feed(['project' => 999999, 'type' => 'nope']));
    }

    public function test_trashed_archived_and_other_workspaces_work_is_left_out()
    {
        $kept = $this->task();
        $this->task()->delete();
        $archived = Project::factory()->for($this->team)->create();
        $this->task([], $archived);
        $archived->forceFill(['archived_at' => now()])->save();
        $outsider = User::factory()->create();
        $foreign = Project::factory()->for($outsider->currentTeam)->create();
        $this->task([], $foreign);

        $feed = $this->feed();

        $this->assertCount(1, $feed);
        $this->assertSame([$kept->id], array_column($feed[0]['tasks'], 'id'));
        $this->assertCount(1, $this->feed(['project' => $foreign->id]));
    }

    public function test_approvals_only_show_while_the_module_is_on()
    {
        $task = $this->task();
        $this->travel(1)->hours();
        $task->recordActivity('approval_approved');

        $this->assertSame(['created'], array_column($this->feed(), 'type'));

        $this->team->update(['features' => ['approvals' => true]]);

        $this->assertSame(['approval_approved', 'created'], array_column($this->feed(), 'type'));
    }

    public function test_clients_and_outsiders_cannot_see_it()
    {
        $this->actingAs($this->member(TeamRole::Client))->get(route('activity', $this->team))->assertForbidden();
        $this->actingAs(User::factory()->create())->get(route('activity', $this->team))->assertForbidden();
        $this->actingAs($this->member(TeamRole::Member))->get(route('activity', $this->team))->assertOk();
    }
}
