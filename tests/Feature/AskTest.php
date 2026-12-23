<?php

namespace Tests\Feature;

use Anthropic\Client;
use App\Assistant\Assistant;
use App\Enums\TeamRole;
use App\Models\AskAction;
use App\Models\AskConversation;
use App\Models\AskMessage;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Task;
use App\Models\Team;
use App\Models\User;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AskTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    /**
     * Every request the app sent to the (faked) Claude API.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.key' => 'test-key']);

        $this->user = User::factory()->create(['name' => 'Olivia Owner']);
        $this->team = $this->user->currentTeam;
        $this->team->update(['features' => ['assistant' => true]]);
    }

    /**
     * Has the Claude API reply with these messages, in order.
     *
     * @param  array<int, Response>  $replies
     */
    private function claudeReplies(array $replies): void
    {
        $stack = HandlerStack::create(new MockHandler($replies));
        $stack->push(Middleware::history($this->sent));

        $this->app->bind(Client::class, fn () => new Client(
            apiKey: 'test-key',
            requestOptions: [
                'transporter' => new GuzzleClient(['handler' => $stack]),
                'streamingTransporter' => new GuzzleClient(['handler' => $stack, 'stream' => true]),
                'maxRetries' => 0,
            ],
        ));
    }

    /**
     * @param  array<int, array<string, mixed>>  $content
     */
    private function reply(array $content, string $stopReason = 'end_turn'): Response
    {
        // The API streams a reply as events: the message opens, each block
        // arrives in pieces, then the message closes with why it stopped.
        $events = [['type' => 'message_start', 'message' => [
            'id' => 'msg_'.fake()->uuid(),
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-opus-5-5',
            'content' => [],
            'stop_reason' => null,
            'stop_sequence' => null,
            'usage' => ['input_tokens' => 100, 'output_tokens' => 1],
        ]]];

        foreach ($content as $index => $block) {
            if ($block['type'] === 'text') {
                $events[] = ['type' => 'content_block_start', 'index' => $index, 'content_block' => ['type' => 'text', 'text' => '']];

                // Split in two so the pieces have to be joined back up.
                foreach (mb_str_split($block['text'], max(1, (int) ceil(mb_strlen($block['text']) / 2))) as $piece) {
                    $events[] = ['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'text_delta', 'text' => $piece]];
                }
            } else {
                $events[] = ['type' => 'content_block_start', 'index' => $index, 'content_block' => [...$block, 'input' => (object) []]];
                $events[] = ['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'input_json_delta', 'partial_json' => json_encode($block['input'])]];
            }

            $events[] = ['type' => 'content_block_stop', 'index' => $index];
        }

        $events[] = ['type' => 'message_delta', 'delta' => ['stop_reason' => $stopReason, 'stop_sequence' => null], 'usage' => ['output_tokens' => 20]];
        $events[] = ['type' => 'message_stop'];

        return new Response(200, ['Content-Type' => 'text/event-stream'], implode('', array_map(
            fn (array $event) => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n",
            $events,
        )));
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function toolCall(string $name, array $input = [], string $id = 'toolu_1'): Response
    {
        return $this->reply([['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => (object) $input]], 'tool_use');
    }

    private function says(string $text): Response
    {
        return $this->reply([['type' => 'text', 'text' => $text]]);
    }

    private function ask(string $question, ?User $user = null, ?int $conversation = null): TestResponse
    {
        return $this->actingAs($user ?? $this->user)
            ->postJson(route('ask.answer', $this->team), ['question' => $question, 'conversation' => $conversation]);
    }

    /**
     * The events the endpoint streamed back, as [name, data] pairs.
     *
     * @return array<int, array{0: string, 1: array<string, mixed>}>
     */
    private function streamed(TestResponse $response): array
    {
        $response->assertOk()->assertHeader('Content-Type', 'text/event-stream; charset=utf-8');

        preg_match_all('/^event: (\w+)\ndata: (.+)$/m', $response->streamedContent(), $matches, PREG_SET_ORDER);

        return array_map(fn (array $match) => [$match[1], json_decode($match[2], true)], $matches);
    }

    /**
     * The body of the nth request sent to Claude.
     *
     * @return array<string, mixed>
     */
    private function sentBody(int $index): array
    {
        return json_decode((string) $this->sent[$index]['request']->getBody(), true);
    }

    public function test_the_page_needs_the_ask_module()
    {
        $this->actingAs($this->user)
            ->get(route('ask', $this->team))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('ask')->where('configured', true));

        $this->team->update(['features' => []]);

        $this->actingAs($this->user)->get(route('ask', $this->team))->assertNotFound();
        $this->ask('Anything overdue?')->assertNotFound();
    }

    public function test_clients_get_neither_the_page_nor_answers()
    {
        $client = User::factory()->create();
        $this->team->members()->attach($client, ['role' => TeamRole::Client->value]);

        $this->actingAs($client)->get(route('ask', $this->team))->assertNotFound();
        $this->ask('Anything overdue?', $client)->assertNotFound();
    }

    public function test_guests_are_sent_to_log_in()
    {
        $this->get(route('ask', $this->team))->assertRedirect(route('login'));
    }

    public function test_the_page_says_when_no_api_key_is_set()
    {
        config(['services.anthropic.key' => null]);

        $this->actingAs($this->user)
            ->get(route('ask', $this->team))
            ->assertInertia(fn (Assert $page) => $page->where('configured', false));

        $this->ask('Anything overdue?')->assertStatus(503);
    }

    public function test_it_looks_things_up_for_the_model_and_returns_its_answer()
    {
        $project = Project::factory()->for($this->team)->create(['name' => 'Website relaunch', 'key' => 'WEB']);
        $late = Task::factory()->for($project)->create(['title' => 'Fix the footer', 'due_date' => today()->subDays(3)]);
        Task::factory()->for($project)->create(['title' => 'Not late', 'due_date' => today()->addWeek()]);

        $this->claudeReplies([
            $this->toolCall('find_tasks', ['due' => 'overdue']),
            $this->says("One task is overdue: **Fix the footer** (WEB-{$late->number}). GHOST-9 is not real."),
        ]);

        $answer = "One task is overdue: **Fix the footer** (WEB-{$late->number}). GHOST-9 is not real.";
        $events = $this->streamed($this->ask('What is overdue?'));

        // The lookup is announced, the answer arrives in pieces, then whole.
        $this->assertSame(['lookup', 'text', 'text', 'done'], array_column($events, 0));
        $this->assertSame(['tool' => 'find_tasks'], $events[0][1]);
        $this->assertSame($answer, $events[1][1]['text'].$events[2][1]['text']);
        $this->assertSame([
            'answer' => $answer,
            // Only keys that are real tasks become links.
            'tasks' => ["WEB-{$late->number}" => route('projects.show', [$this->team, $project, 'task' => $late->id])],
            'lookups' => ['find_tasks'],
            'actions' => [],
            'conversation' => AskConversation::sole()->id,
        ], $events[3][1]);

        $this->assertCount(2, $this->sent);

        $first = $this->sentBody(0);
        $this->assertSame('claude-opus-5-5', $first['model']);
        $this->assertSame(['find_tasks', 'get_task', 'search_text', 'list_projects', 'recent_activity', 'project_metrics', 'team_workload', 'task_risks', 'create_task', 'update_task', 'add_comment', 'delete_task', 'edit_comment', 'remove_comment'], array_column($first['tools'], 'name'));
        $this->assertStringContainsString('Olivia Owner (the person asking)', $first['system']);
        $this->assertStringContainsString('WEB: Website relaunch', $first['system']);
        $this->assertSame([['role' => 'user', 'content' => 'What is overdue?']], $first['messages']);

        // The second request carries the model's call and what the tool found.
        $result = $this->sentBody(1)['messages'][2]['content'][0];
        $this->assertSame('tool_result', $result['type']);
        $this->assertSame('toolu_1', $result['tool_use_id']);
        $this->assertSame(['Fix the footer'], array_column(json_decode($result['content'], true)['tasks'], 'title'));
    }

    public function test_ask_streams_report_lookups_and_links_report_tasks(): void
    {
        $project = Project::factory()->for($this->team)->create(['key' => 'WEB']);
        $task = Task::factory()->for($project)->create(['due_date' => today()->subDay()]);
        $this->claudeReplies([
            $this->toolCall('project_metrics', ['period' => 'last_month'], 'toolu_metrics'),
            $this->toolCall('team_workload', [], 'toolu_load'),
            $this->toolCall('task_risks', ['risk' => 'overdue'], 'toolu_risks'),
            $this->says("WEB-{$task->number} is overdue."),
        ]);
        $events = $this->streamed($this->ask('Review delivery, workload and overdue tasks.'));
        $last = last($events)[1];
        $this->assertSame(['project_metrics', 'team_workload', 'task_risks'], $last['lookups']);
        $this->assertArrayHasKey("WEB-{$task->number}", $last['tasks']);
        $this->assertSame([], $last['actions']);
        $this->assertSame($last['lookups'], array_column($last['reports'], 'type'));
        $this->assertSame($project->id, $last['reports'][0]['projectIds']['WEB']);
        $this->assertSame($task->id, $last['reports'][2]['taskIds']["WEB-{$task->number}"]);
        $this->assertArrayNotHasKey('taskIds', json_decode($this->sentBody(3)['messages'][6]['content'][0]['content'], true));
        $this->assertSame(1, json_decode($this->sentBody(1)['messages'][2]['content'][0]['content'], true)['totals']['now']['overdue']);
        $this->assertSame(1, json_decode($this->sentBody(2)['messages'][4]['content'][0]['content'], true)['totals']['tasks']['open']);
        $this->assertSame(1, json_decode($this->sentBody(3)['messages'][6]['content'][0]['content'], true)['total']);
    }

    public function test_reports_keep_the_original_figures_and_recheck_task_links_when_reopened(): void
    {
        $project = Project::factory()->for($this->team)->create(['key' => 'WEB']);
        $task = Task::factory()->for($project)->create(['title' => 'Late delivery', 'due_date' => today()->subDay()]);
        $this->claudeReplies([
            $this->toolCall('task_risks', ['project' => 'WEB', 'risk' => 'overdue'], 'toolu_first'),
            $this->toolCall('task_risks', ['risk' => 'overdue', 'project' => 'WEB'], 'toolu_repeat'),
            $this->says('One overdue task.'),
        ]);
        $last = last($this->streamed($this->ask('Show an overdue report.')))[1];
        $this->assertCount(1, $last['reports']);
        $chat = AskConversation::sole();
        $url = route('ask.chats.show', [$this->team, $chat]);
        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->where("conversation.turns.1.reports.0.taskIds.WEB-{$task->number}", $task->id)
            ->where('conversation.turns.1.reports.0.scope.project', 'WEB'));
        $task->delete();
        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('conversation.turns.1.reports.0.data.total', 1)
            ->where('conversation.turns.1.reports.0.data.tasks.0.title', 'Late delivery')
            ->where('conversation.turns.1.reports.0.taskIds', []));
        $this->assertStringNotContainsString('Late delivery', json_encode($chat->history(), JSON_THROW_ON_ERROR));
    }

    public function test_failed_and_unavailable_reports_are_never_attached(): void
    {
        $this->claudeReplies([
            $this->toolCall('task_risks', ['risk' => 'blocked'], 'toolu_disabled'),
            $this->toolCall('project_metrics', ['period' => 'invalid'], 'toolu_invalid'),
            $this->says('Unable to produce the requested reports.'),
        ]);
        $last = last($this->streamed($this->ask('Show blocked work.')))[1];
        $this->assertArrayNotHasKey('reports', $last);
        $this->assertNull(AskMessage::where('role', 'assistant')->sole()->reports);
    }

    public function test_a_bad_tool_call_goes_back_to_the_model_as_an_error()
    {
        $this->claudeReplies([
            $this->toolCall('find_tasks', ['assignee' => 'Nobody Real']),
            $this->says('I could not find that person.'),
        ]);

        $events = $this->streamed($this->ask('What is Nobody Real doing?'));

        $this->assertSame('I could not find that person.', last($events)[1]['answer']);

        $result = $this->sentBody(1)['messages'][2]['content'][0];
        $this->assertTrue($result['is_error']);
        $this->assertStringContainsString('Olivia Owner', $result['content']);
    }

    public function test_the_model_is_made_to_answer_once_it_runs_out_of_lookups()
    {
        $this->claudeReplies([
            ...array_map(fn (int $round) => $this->toolCall('list_projects', [], "toolu_{$round}"), range(1, Assistant::MAX_ROUNDS)),
            $this->says('Here is what I found.'),
        ]);

        $events = $this->streamed($this->ask('Tell me everything'));

        $this->assertSame('Here is what I found.', last($events)[1]['answer']);

        $this->assertCount(Assistant::MAX_ROUNDS + 1, $this->sent);
        $this->assertSame('auto', $this->sentBody(Assistant::MAX_ROUNDS - 1)['tool_choice']['type']);
        $this->assertSame('none', $this->sentBody(Assistant::MAX_ROUNDS)['tool_choice']['type']);
    }

    public function test_a_failed_api_call_gives_a_plain_message()
    {
        $this->claudeReplies([
            new Response(500, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'Boom']])),
        ]);

        // The stream has already begun by the time the API fails, so the
        // failure arrives as an event rather than a status.
        $this->assertSame(
            [['error', ['message' => 'The answer didn\'t come through. Try again in a moment.', 'conversation' => 1]]],
            $this->streamed($this->ask('What is overdue?')),
        );
    }

    public function test_a_workspace_has_a_daily_allowance()
    {
        config(['services.anthropic.daily_questions' => 1]);
        $this->claudeReplies([$this->says('First.')]);

        $this->streamed($this->ask('One'));
        $this->ask('Two')->assertStatus(429);
        $this->assertCount(1, $this->sent);
    }

    public function test_a_question_is_required()
    {
        $this->ask('')->assertStatus(422);
        $this->ask(str_repeat('a', 4001))->assertStatus(422);

        $this->assertSame(0, AskConversation::count());
    }

    public function test_a_chat_is_saved_and_named_after_its_first_question()
    {
        $this->claudeReplies([$this->says('Nothing is overdue.'), $this->says('Yes, quite sure.')]);

        $first = $this->streamed($this->ask("  What is\n overdue?  "));
        $conversation = AskConversation::sole();

        $this->assertSame('What is overdue?', $conversation->title);
        $this->assertTrue($conversation->user->is($this->user));
        $this->assertTrue($conversation->team->is($this->team));
        $this->assertSame($conversation->id, last($first)[1]['conversation']);

        $this->streamed($this->ask('Are you sure?', conversation: $conversation->id));

        $this->assertSame(1, AskConversation::count());
        $this->assertSame(
            [['user', "What is\n overdue?"], ['assistant', 'Nothing is overdue.'], ['user', 'Are you sure?'], ['assistant', 'Yes, quite sure.']],
            $conversation->messages()->get()->map(fn (AskMessage $message) => [$message->role, $message->content])->all(),
        );

        // The follow-up went to the model with the saved turns before it.
        $this->assertSame([
            ['role' => 'user', 'content' => "What is\n overdue?"],
            ['role' => 'assistant', 'content' => 'Nothing is overdue.'],
            ['role' => 'user', 'content' => 'Are you sure?'],
        ], $this->sentBody(1)['messages']);
    }

    public function test_a_question_is_kept_even_when_the_answer_fails()
    {
        $this->claudeReplies([new Response(500, ['Content-Type' => 'application/json'], '{}')]);

        $this->streamed($this->ask('What is overdue?'));

        $this->assertSame(['user'], AskConversation::sole()->messages()->pluck('role')->all());
    }

    public function test_only_the_latest_turns_go_back_to_the_model()
    {
        $conversation = AskConversation::create(['team_id' => $this->team->id, 'user_id' => $this->user->id, 'title' => 'Long chat']);

        foreach (range(1, AskConversation::HISTORY + 4) as $turn) {
            $conversation->messages()->create(['role' => $turn % 2 ? 'user' : 'assistant', 'content' => "Turn {$turn}"]);
        }

        $this->claudeReplies([$this->says('Noted.')]);
        $this->streamed($this->ask('One more', conversation: $conversation->id));

        $messages = $this->sentBody(0)['messages'];

        $this->assertLessThanOrEqual(AskConversation::HISTORY, count($messages));
        $this->assertSame('user', $messages[0]['role']);
        $this->assertSame('One more', last($messages)['content']);
    }

    public function test_the_page_lists_recent_chats_and_reopens_one()
    {
        $project = Project::factory()->for($this->team)->create(['key' => 'WEB']);
        $task = Task::factory()->for($project)->create();

        $older = AskConversation::create(['team_id' => $this->team->id, 'user_id' => $this->user->id, 'title' => 'Older chat']);
        $older->forceFill(['updated_at' => now()->subDays(3)])->save();
        $newer = AskConversation::create(['team_id' => $this->team->id, 'user_id' => $this->user->id, 'title' => 'Newer chat']);
        $newer->messages()->create(['role' => 'user', 'content' => 'What is next?']);
        $newer->messages()->create(['role' => 'assistant', 'content' => "Look at WEB-{$task->number}."]);

        // Someone else's chat, and one of mine in another workspace.
        $colleague = User::factory()->create();
        $this->team->members()->attach($colleague, ['role' => TeamRole::Member->value]);
        $theirs = AskConversation::create(['team_id' => $this->team->id, 'user_id' => $colleague->id, 'title' => 'Not mine']);
        $elsewhere = Team::factory()->create();
        AskConversation::create(['team_id' => $elsewhere->id, 'user_id' => $this->user->id, 'title' => 'Another workspace']);

        $this->actingAs($this->user)
            ->get(route('ask', $this->team))
            ->assertInertia(fn (Assert $page) => $page
                ->where('conversation', null)
                ->where('recent.0.title', 'Newer chat')
                ->where('recent.1.title', 'Older chat')
                ->count('recent', 2));

        $this->actingAs($this->user)
            ->get(route('ask.chats.show', [$this->team, $newer]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('conversation.id', $newer->id)
                ->where('conversation.turns.1.content', "Look at WEB-{$task->number}.")
                ->where("conversation.tasks.WEB-{$task->number}", route('projects.show', [$this->team, $project, 'task' => $task->id])));

        $this->actingAs($this->user)->get(route('ask.chats.show', [$this->team, $theirs]))->assertNotFound();
        $this->ask('Hello', conversation: $theirs->id)->assertNotFound();
    }

    public function test_a_chat_can_be_deleted_by_its_owner_only()
    {
        $conversation = AskConversation::create(['team_id' => $this->team->id, 'user_id' => $this->user->id, 'title' => 'Mine']);
        $conversation->messages()->create(['role' => 'user', 'content' => 'Hello']);

        $colleague = User::factory()->create();
        $this->team->members()->attach($colleague, ['role' => TeamRole::Member->value]);

        $this->actingAs($colleague)->delete(route('ask.chats.destroy', [$this->team, $conversation]))->assertNotFound();
        $this->assertSame(1, AskConversation::count());

        $this->actingAs($this->user)
            ->delete(route('ask.chats.destroy', [$this->team, $conversation]))
            ->assertRedirect(route('ask', $this->team));

        $this->assertSame(0, AskConversation::count());
        $this->assertSame(0, AskMessage::count());
    }

    /**
     * A project with a colleague to assign to, for the tests of proposed changes.
     *
     * @return array{0: Project, 1: User}
     */
    private function projectAndColleague(): array
    {
        $project = Project::factory()->for($this->team)->create(['name' => 'Website relaunch', 'key' => 'WEB']);
        $sam = User::factory()->create(['name' => 'Sam Taylor']);
        $this->team->members()->attach($sam, ['role' => TeamRole::Member->value]);

        return [$project, $sam];
    }

    public function test_a_new_task_is_only_proposed_until_the_person_confirms()
    {
        [$project, $sam] = $this->projectAndColleague();
        $due = today()->addWeek()->toDateString();

        $this->claudeReplies([
            $this->toolCall('create_task', ['project' => 'web', 'title' => 'Write the launch post', 'assignee' => 'sam', 'priority' => 'high', 'due_date' => $due, 'status' => 'in progress']),
            $this->says('I have put that forward for you to confirm.'),
        ]);

        $done = last($this->streamed($this->ask('Add a task for Sam to write the launch post')))[1];

        // Nothing has been made yet; the reply carries a card instead.
        $this->assertSame(0, Task::count());
        $action = AskAction::sole();
        $this->assertSame(AskAction::PENDING, $action->status);
        $this->assertSame($done['conversation'], $action->ask_conversation_id);
        $this->assertSame(AskMessage::where('role', 'assistant')->sole()->id, $action->ask_message_id);
        $this->assertSame([[
            'id' => $action->id,
            'type' => 'create_task',
            'status' => 'pending',
            'heading' => 'Create a task in Website relaunch',
            'changes' => [
                ['label' => 'Title', 'value' => 'Write the launch post'],
                ['label' => 'Status', 'value' => 'In progress'],
                ['label' => 'Priority', 'value' => 'High'],
                ['label' => 'Assignee', 'value' => 'Sam Taylor'],
                ['label' => 'Due date', 'value' => today()->addWeek()->format('j M Y')],
            ],
            'task' => null,
        ]], $done['actions']);

        // The model was told it is waiting, not done.
        $result = json_decode($this->sentBody(1)['messages'][2]['content'][0]['content'], true);
        $this->assertStringContainsString('Nothing has changed yet', $result['status']);

        $response = $this->actingAs($this->user)->postJson(route('ask.actions.confirm', [$this->team, $action]))->assertOk();

        $task = Task::sole();
        $this->assertSame('Write the launch post', $task->title);
        $this->assertTrue($task->project->is($project));
        $this->assertSame($sam->id, $task->assignee_id);
        $this->assertSame('In progress', $task->status->name);
        $this->assertSame($due, $task->due_date->toDateString());
        $this->assertSame($this->user->id, $task->created_by);

        $response->assertJsonPath('status', 'done')
            ->assertJsonPath('task.key', "WEB-{$task->number}")
            ->assertJsonPath('task.url', route('projects.show', [$this->team, $project, 'task' => $task->id]));

        // A second click changes nothing.
        $this->actingAs($this->user)->postJson(route('ask.actions.confirm', [$this->team, $action]))->assertStatus(422);
        $this->assertSame(1, Task::count());
    }

    public function test_changes_to_a_task_are_proposed_then_applied_on_confirming()
    {
        [$project, $sam] = $this->projectAndColleague();
        $task = Task::factory()->for($project)->create(['title' => 'Fix the footer', 'assignee_id' => null, 'due_date' => today(), 'priority' => null]);

        $this->claudeReplies([
            $this->toolCall('update_task', ['key' => "WEB-{$task->number}", 'assignee' => 'Sam Taylor', 'status' => 'Done', 'due_date' => 'none']),
            $this->says('Proposed.'),
        ]);

        $done = last($this->streamed($this->ask('Give the footer task to Sam and mark it done')))[1];

        $this->assertSame("Update WEB-{$task->number}: Fix the footer", $done['actions'][0]['heading']);
        $this->assertSame(
            [['label' => 'Status', 'value' => 'Done'], ['label' => 'Assignee', 'value' => 'Sam Taylor'], ['label' => 'Due date', 'value' => 'None']],
            $done['actions'][0]['changes'],
        );
        $this->assertNull($task->fresh()->assignee_id);

        $this->actingAs($this->user)
            ->postJson(route('ask.actions.confirm', [$this->team, $done['actions'][0]['id']]))
            ->assertOk()
            ->assertJsonPath('task.key', "WEB-{$task->number}");

        $task->refresh();
        $this->assertSame($sam->id, $task->assignee_id);
        $this->assertNotNull($task->completed_at);
        $this->assertNull($task->due_date);
        $this->assertSame('Fix the footer', $task->title);
        // The change is on the task's history under the person who confirmed it.
        $this->assertSame($this->user->id, $task->activities()->where('type', 'assigned')->sole()->user_id);
    }

    public function test_a_cancelled_proposal_cannot_be_confirmed_and_the_model_hears_the_outcome()
    {
        [$project] = $this->projectAndColleague();

        $this->claudeReplies([
            $this->toolCall('create_task', ['project' => 'WEB', 'title' => 'First idea']),
            $this->toolCall('create_task', ['project' => 'WEB', 'title' => 'Second idea'], 'toolu_2'),
            $this->says('Two tasks put forward.'),
            $this->says('Understood.'),
        ]);

        $done = last($this->streamed($this->ask('Add two tasks')))[1];
        [$first, $second] = array_column($done['actions'], 'id');

        $this->actingAs($this->user)->postJson(route('ask.actions.dismiss', [$this->team, $first]))->assertOk()->assertJsonPath('status', 'dismissed');
        $this->actingAs($this->user)->postJson(route('ask.actions.confirm', [$this->team, $first]))->assertStatus(422);
        $this->actingAs($this->user)->postJson(route('ask.actions.confirm', [$this->team, $second]))->assertOk();

        // Cancelling afterwards doesn't undo a confirmed change.
        $this->actingAs($this->user)->postJson(route('ask.actions.dismiss', [$this->team, $second]))->assertJsonPath('status', 'done');
        $this->assertSame(['Second idea'], Task::pluck('title')->all());

        $this->streamed($this->ask('Thanks', conversation: $done['conversation']));

        $earlier = $this->sentBody(3)['messages'][1]['content'];
        $this->assertStringContainsString('Two tasks put forward.', $earlier);
        $this->assertStringContainsString('[Proposed: Create a task in Website relaunch. The person cancelled it.]', $earlier);
        $this->assertStringContainsString('The person confirmed it; the new task is WEB-'.Task::sole()->number.'.]', $earlier);

        // Reopening the chat brings the cards back as they now stand.
        $this->actingAs($this->user)
            ->get(route('ask.chats.show', [$this->team, $done['conversation']]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('conversation.turns.1.actions.0.status', 'dismissed')
                ->where('conversation.turns.1.actions.1.status', 'done')
                ->where('conversation.turns.1.actions.1.task.key', 'WEB-'.Task::sole()->number));
    }

    public function test_a_proposal_the_model_gets_wrong_goes_back_to_it_and_nothing_is_saved()
    {
        [$project] = $this->projectAndColleague();
        $task = Task::factory()->for($project)->create();

        $this->claudeReplies([
            $this->toolCall('create_task', ['project' => 'WEB', 'title' => 'Bad status', 'status' => 'Shipped']),
            $this->toolCall('update_task', ['key' => "WEB-{$task->number}"], 'toolu_2'),
            $this->toolCall('update_task', ['key' => 'WEB-999', 'title' => 'Ghost'], 'toolu_3'),
            $this->says('I could not do that.'),
        ]);

        $done = last($this->streamed($this->ask('Do some things')))[1];

        $this->assertSame([], $done['actions']);
        $this->assertSame(0, AskAction::count());

        $error = $this->sentBody(1)['messages'][2]['content'][0];
        $this->assertTrue($error['is_error']);
        $this->assertStringContainsString('Its statuses are: To do, In progress, Review, Done.', $error['content']);
        $this->assertTrue($this->sentBody(2)['messages'][4]['content'][0]['is_error']);
        $this->assertTrue($this->sentBody(3)['messages'][6]['content'][0]['is_error']);
    }

    public function test_only_the_chats_owner_can_act_on_its_proposals()
    {
        [$project, $sam] = $this->projectAndColleague();

        $this->claudeReplies([$this->toolCall('create_task', ['project' => 'WEB', 'title' => 'Mine to confirm']), $this->says('Proposed.')]);
        $action = last($this->streamed($this->ask('Add a task')))[1]['actions'][0]['id'];

        $this->actingAs($sam)->postJson(route('ask.actions.confirm', [$this->team, $action]))->assertNotFound();
        $this->actingAs($sam)->postJson(route('ask.actions.dismiss', [$this->team, $action]))->assertNotFound();

        $this->assertSame(AskAction::PENDING, AskAction::sole()->status);
        $this->assertSame(0, Task::count());
    }

    public function test_confirming_fails_cleanly_when_the_proposal_has_gone_stale()
    {
        [$project, $sam] = $this->projectAndColleague();

        $this->claudeReplies([$this->toolCall('create_task', ['project' => 'WEB', 'title' => 'For Sam', 'assignee' => 'sam']), $this->says('Proposed.')]);
        $action = last($this->streamed($this->ask('Add a task for Sam')))[1]['actions'][0]['id'];

        // Sam leaves before the card is confirmed.
        $this->team->members()->detach($sam);

        $this->actingAs($this->user)
            ->postJson(route('ask.actions.confirm', [$this->team, $action]))
            ->assertStatus(422)
            ->assertJsonPath('message', 'That person is no longer in the workspace.');

        $this->assertSame(AskAction::PENDING, AskAction::sole()->status);

        $project->forceFill(['archived_at' => now()])->save();

        $this->actingAs($this->user)
            ->postJson(route('ask.actions.confirm', [$this->team, $action]))
            ->assertStatus(422)
            ->assertJsonPath('message', 'The project this was for is no longer there.');

        $this->assertSame(0, Task::count());
    }

    public function test_a_comment_is_only_posted_once_the_person_confirms()
    {
        [$project, $sam] = $this->projectAndColleague();
        $task = Task::factory()->for($project)->create(['title' => 'Fix the footer', 'assignee_id' => $sam->id]);
        $body = "The designs are approved.\nGo ahead when ready.";

        $this->claudeReplies([
            $this->toolCall('add_comment', ['key' => "web-{$task->number}", 'body' => "  {$body}  "]),
            $this->toolCall('add_comment', ['key' => "WEB-{$task->number}", 'body' => 'Budget is tight on this one.', 'internal' => true], 'toolu_2'),
            $this->toolCall('add_comment', ['key' => 'WEB-999', 'body' => 'Ghost'], 'toolu_3'),
            $this->says('Two comments put forward.'),
        ]);

        $done = last($this->streamed($this->ask('Tell Sam the designs are approved, and note the budget internally')))[1];

        $this->assertSame(0, Comment::count());
        $this->assertSame([
            [
                'heading' => "Comment on WEB-{$task->number}: Fix the footer",
                'changes' => [['label' => 'Comment', 'value' => $body], ['label' => 'Seen by', 'value' => 'Everyone on the task, clients included']],
            ],
            [
                'heading' => "Comment on WEB-{$task->number}: Fix the footer",
                'changes' => [['label' => 'Comment', 'value' => 'Budget is tight on this one.'], ['label' => 'Seen by', 'value' => 'The team only (an internal note)']],
            ],
        ], array_map(fn (array $action) => ['heading' => $action['heading'], 'changes' => $action['changes']], $done['actions']));

        // The task that doesn't exist went back to the model as an error.
        $this->assertTrue($this->sentBody(3)['messages'][6]['content'][0]['is_error']);

        foreach ($done['actions'] as $action) {
            $this->actingAs($this->user)
                ->postJson(route('ask.actions.confirm', [$this->team, $action['id']]))
                ->assertOk()
                ->assertJsonPath('status', 'done')
                ->assertJsonPath('task.key', "WEB-{$task->number}");
        }

        $comments = $task->comments()->get();
        $this->assertSame([$body, 'Budget is tight on this one.'], $comments->pluck('body')->all());
        $this->assertSame([false, true], $comments->pluck('is_internal')->all());
        // Posted as the person who confirmed, not as some assistant account.
        $this->assertSame([$this->user->id, $this->user->id], $comments->pluck('user_id')->all());

        $this->actingAs($this->user)->postJson(route('ask.actions.confirm', [$this->team, $done['actions'][0]['id']]))->assertStatus(422);
        $this->assertSame(2, Comment::count());
    }

    public function test_a_comment_cannot_be_confirmed_once_its_task_is_in_the_trash()
    {
        [$project] = $this->projectAndColleague();
        $task = Task::factory()->for($project)->create();

        $this->claudeReplies([$this->toolCall('add_comment', ['key' => "WEB-{$task->number}", 'body' => 'Too late']), $this->says('Proposed.')]);
        $action = last($this->streamed($this->ask('Comment on it')))[1]['actions'][0]['id'];

        $task->moveToTrash($this->user);

        $this->actingAs($this->user)
            ->postJson(route('ask.actions.confirm', [$this->team, $action]))
            ->assertStatus(422)
            ->assertJsonPath('message', 'The task this was for is no longer there.');

        $this->assertSame(0, Comment::count());
    }

    public function test_a_task_is_only_moved_to_the_trash_once_the_person_confirms()
    {
        [$project] = $this->projectAndColleague();
        $doomed = Task::factory()->for($project)->create(['title' => 'Old idea']);
        $spared = Task::factory()->for($project)->create(['title' => 'Keep me']);

        $this->claudeReplies([
            $this->toolCall('delete_task', ['key' => "WEB-{$doomed->number}"]),
            $this->toolCall('delete_task', ['key' => "WEB-{$spared->number}"], 'toolu_2'),
            $this->toolCall('delete_task', ['key' => 'WEB-999'], 'toolu_3'),
            $this->says('Two deletions put forward.'),
        ]);

        $done = last($this->streamed($this->ask('Delete the old idea and the other one')))[1];
        [$first, $second] = $done['actions'];

        $this->assertSame("Delete WEB-{$doomed->number}: Old idea", $first['heading']);
        $this->assertSame([['label' => 'Goes to', 'value' => 'The trash, where it can be restored for 30 days']], $first['changes']);
        $this->assertTrue($this->sentBody(3)['messages'][6]['content'][0]['is_error']);
        $this->assertSame(2, Task::count());

        $this->actingAs($this->user)
            ->postJson(route('ask.actions.confirm', [$this->team, $first['id']]))
            ->assertOk()
            ->assertJsonPath('status', 'done')
            // The card still names the task, but there is nothing left to link to.
            ->assertJsonPath('heading', "Delete WEB-{$doomed->number}: Old idea")
            ->assertJsonPath('task', null);

        $this->actingAs($this->user)->postJson(route('ask.actions.dismiss', [$this->team, $second['id']]))->assertOk();
        $this->actingAs($this->user)->postJson(route('ask.actions.confirm', [$this->team, $second['id']]))->assertStatus(422);

        // In the trash under the person who confirmed, and restorable; the other is untouched.
        $this->assertSame(['Keep me'], Task::pluck('title')->all());
        $trashed = Task::onlyTrashed()->sole();
        $this->assertTrue($trashed->is($doomed));
        $this->assertSame($this->user->id, $trashed->deleted_by);
        $trashed->restore();
        $this->assertSame(2, Task::count());
    }

    public function test_a_client_cannot_have_a_deletion_carried_out()
    {
        [$project] = $this->projectAndColleague();
        $task = Task::factory()->for($project)->create();

        $this->claudeReplies([$this->toolCall('delete_task', ['key' => "WEB-{$task->number}"]), $this->says('Proposed.')]);
        $action = last($this->streamed($this->ask('Delete it')))[1]['actions'][0]['id'];

        // Demoted to a client before confirming: Ask itself is now closed to them.
        $this->team->members()->updateExistingPivot($this->user->id, ['role' => TeamRole::Client->value]);
        User::flushMembershipCache();

        $this->actingAs($this->user)->postJson(route('ask.actions.confirm', [$this->team, $action]))->assertNotFound();
        $this->assertSame(1, Task::count());
    }

    public function test_the_person_can_have_their_own_comment_edited_and_removed()
    {
        [$project, $sam] = $this->projectAndColleague();
        $task = Task::factory()->for($project)->create(['title' => 'Fix the footer']);
        $mine = $task->comments()->create(['user_id' => $this->user->id, 'body' => "Ask @[Sam Taylor](user:{$sam->id}) about teh designs"]);
        $theirs = $task->comments()->create(['user_id' => $sam->id, 'body' => 'On it']);

        $this->claudeReplies([
            $this->toolCall('get_task', ['key' => "WEB-{$task->number}"]),
            $this->toolCall('edit_comment', ['comment_id' => $mine->id, 'body' => 'Ask @Sam Taylor about the designs']),
            $this->toolCall('edit_comment', ['comment_id' => $theirs->id, 'body' => 'Not on it'], 'toolu_2'),
            $this->toolCall('remove_comment', ['comment_id' => $theirs->id], 'toolu_3'),
            $this->says('Edit put forward.'),
            $this->toolCall('remove_comment', ['comment_id' => $mine->id]),
            $this->says('Removal put forward.'),
        ]);

        $done = last($this->streamed($this->ask('Fix the typo in my comment on the footer task')))[1];

        // The model was shown which comments are this person's.
        $seen = json_decode($this->sentBody(1)['messages'][2]['content'][0]['content'], true)['comments'];
        $this->assertSame([['id' => $mine->id, 'yours' => true], ['id' => $theirs->id, 'yours' => null]], array_map(fn (array $comment) => ['id' => $comment['id'], 'yours' => $comment['yours'] ?? null], $seen));

        // Someone else's comment is refused, for editing and for removing.
        $this->assertStringContainsString('written by Sam Taylor', $this->sentBody(3)['messages'][6]['content'][0]['content']);
        $this->assertTrue($this->sentBody(4)['messages'][8]['content'][0]['is_error']);

        $this->assertCount(1, $done['actions']);
        $this->assertSame("Edit your comment on WEB-{$task->number}: Fix the footer", $done['actions'][0]['heading']);
        $this->assertSame([
            ['label' => 'Was', 'value' => 'Ask @Sam Taylor about teh designs'],
            ['label' => 'Now', 'value' => 'Ask @Sam Taylor about the designs'],
        ], $done['actions'][0]['changes']);
        $this->assertStringContainsString('teh', $mine->fresh()->body);

        $this->actingAs($this->user)
            ->postJson(route('ask.actions.confirm', [$this->team, $done['actions'][0]['id']]))
            ->assertOk()
            ->assertJsonPath('task.key', "WEB-{$task->number}");

        // Saved with the mention's link kept, and marked as edited.
        $mine->refresh();
        $this->assertSame("Ask @[Sam Taylor](user:{$sam->id}) about the designs", $mine->body);
        $this->assertNotNull($mine->edited_at);

        $removal = last($this->streamed($this->ask('Actually, remove that comment', conversation: $done['conversation'])))[1]['actions'][0];

        $this->assertSame("Remove your comment on WEB-{$task->number}: Fix the footer", $removal['heading']);
        $this->assertSame([
            ['label' => 'Comment', 'value' => 'Ask @Sam Taylor about the designs'],
            ['label' => 'Removed', 'value' => 'For good. A comment can\'t be restored.'],
        ], $removal['changes']);
        $this->assertSame(2, Comment::count());

        $this->actingAs($this->user)->postJson(route('ask.actions.confirm', [$this->team, $removal['id']]))->assertOk()->assertJsonPath('status', 'done');

        $this->assertSame([$theirs->id], Comment::pluck('id')->all());
    }

    public function test_a_comment_proposal_fails_if_the_comment_changed_or_went_in_the_meantime()
    {
        [$project] = $this->projectAndColleague();
        $task = Task::factory()->for($project)->create();
        $comment = $task->comments()->create(['user_id' => $this->user->id, 'body' => 'First draft']);

        $this->claudeReplies([
            $this->toolCall('edit_comment', ['comment_id' => $comment->id, 'body' => 'Second draft']),
            $this->toolCall('remove_comment', ['comment_id' => $comment->id], 'toolu_2'),
            $this->toolCall('edit_comment', ['comment_id' => $comment->id, 'body' => 'First draft'], 'toolu_3'),
            $this->says('Put forward.'),
        ]);

        [$edit, $removal] = array_column(last($this->streamed($this->ask('Reword it, or remove it')))[1]['actions'], 'id');

        // Proposing what it already says was refused.
        $this->assertSame(2, AskAction::count());

        // They edit it by hand before confirming either card.
        $comment->update(['body' => 'Edited by hand']);

        foreach ([$edit, $removal] as $action) {
            $this->actingAs($this->user)
                ->postJson(route('ask.actions.confirm', [$this->team, $action]))
                ->assertStatus(422)
                ->assertJsonPath('message', 'The comment has been changed since this was put forward. Ask again to work from how it reads now.');
        }

        $this->assertSame('Edited by hand', $comment->fresh()->body);

        $comment->delete();

        $this->actingAs($this->user)
            ->postJson(route('ask.actions.confirm', [$this->team, $edit]))
            ->assertStatus(422)
            ->assertJsonPath('message', 'That comment is no longer there.');
    }

    public function test_proposals_are_dropped_when_the_answer_fails()
    {
        $this->projectAndColleague();

        $this->claudeReplies([
            $this->toolCall('create_task', ['project' => 'WEB', 'title' => 'Orphan']),
            new Response(500, ['Content-Type' => 'application/json'], '{}'),
        ]);

        $this->streamed($this->ask('Add a task'));

        $this->assertSame(0, AskAction::count());
    }
}
