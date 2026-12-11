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
            requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0],
        ));
    }

    /**
     * @param  array<int, array<string, mixed>>  $content
     */
    private function reply(array $content, string $stopReason = 'end_turn'): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_'.fake()->uuid(),
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-opus-5-5',
            'content' => $content,
            'stop_reason' => $stopReason,
            'stop_sequence' => null,
            'usage' => ['input_tokens' => 100, 'output_tokens' => 20],
        ]));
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

        $this->ask('What is overdue?')
            ->assertOk()
            ->assertExactJson([
                'answer' => "One task is overdue: **Fix the footer** (WEB-{$late->number}). GHOST-9 is not real.",
                // Only keys that are real tasks become links.
                'tasks' => ["WEB-{$late->number}" => route('projects.show', [$this->team, $project, 'task' => $late->id])],
                'lookups' => ['find_tasks'],
            ]);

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

        $this->ask('What is Nobody Real doing?')->assertOk()->assertJsonPath('answer', 'I could not find that person.');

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

        $this->ask('Tell me everything')->assertOk()->assertJsonPath('answer', 'Here is what I found.');

        $this->assertCount(Assistant::MAX_ROUNDS + 1, $this->sent);
        $this->assertSame('auto', $this->sentBody(Assistant::MAX_ROUNDS - 1)['tool_choice']['type']);
        $this->assertSame('none', $this->sentBody(Assistant::MAX_ROUNDS)['tool_choice']['type']);
    }

    public function test_a_failed_api_call_gives_a_plain_message()
    {
        $this->claudeReplies([
            new Response(500, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'Boom']])),
        ]);

        $this->ask('What is overdue?')->assertStatus(502)->assertJsonPath('message', 'The answer didn\'t come through. Try again in a moment.');
    }

    public function test_a_workspace_has_a_daily_allowance()
    {
        config(['services.anthropic.daily_questions' => 1]);
        $this->claudeReplies([$this->says('First.')]);

        $this->ask('One')->assertOk();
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
