<?php

namespace Tests\Feature;

use Anthropic\Client;
use App\Assistant\Assistant;
use App\Enums\TeamRole;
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

    private function ask(string $question, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->user)
            ->postJson(route('ask.answer', $this->team), ['messages' => [['role' => 'user', 'content' => $question]]]);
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
        ], $events[3][1]);

        $this->assertCount(2, $this->sent);

        $first = $this->sentBody(0);
        $this->assertSame('claude-opus-5-5', $first['model']);
        $this->assertSame(['find_tasks', 'get_task', 'search_text', 'list_projects', 'recent_activity'], array_column($first['tools'], 'name'));
        $this->assertStringContainsString('Olivia Owner (the person asking)', $first['system']);
        $this->assertStringContainsString('WEB: Website relaunch', $first['system']);
        $this->assertSame([['role' => 'user', 'content' => 'What is overdue?']], $first['messages']);

        // The second request carries the model's call and what the tool found.
        $result = $this->sentBody(1)['messages'][2]['content'][0];
        $this->assertSame('tool_result', $result['type']);
        $this->assertSame('toolu_1', $result['tool_use_id']);
        $this->assertSame(['Fix the footer'], array_column(json_decode($result['content'], true)['tasks'], 'title'));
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
            [['error', ['message' => 'The answer didn\'t come through. Try again in a moment.']]],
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

    public function test_the_conversation_must_end_with_a_question()
    {
        $this->actingAs($this->user)
            ->postJson(route('ask.answer', $this->team), ['messages' => [['role' => 'assistant', 'content' => 'Hello']]])
            ->assertStatus(422);

        $this->actingAs($this->user)
            ->postJson(route('ask.answer', $this->team), ['messages' => []])
            ->assertStatus(422);
    }
}
