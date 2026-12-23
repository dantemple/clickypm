<?php

namespace App\Http\Controllers;

use Anthropic\Core\Exceptions\RateLimitException;
use App\Assistant\Assistant;
use App\Assistant\ConfirmAction;
use App\Models\AskAction;
use App\Models\AskConversation;
use App\Models\AskMessage;
use App\Models\Task;
use App\Models\Team;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\StreamedEvent;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The page where people put questions about the workspace's projects and
 * tasks, the endpoint that answers them, and the chats it saves. Part of
 * the Ask module.
 */
class AskController extends Controller
{
    /**
     * How many recent chats the page lists.
     */
    private const RECENT = 8;

    /**
     * A fresh chat, or with $chat one of this person's saved ones.
     */
    public function show(Request $request, Team $current_team, Assistant $assistant, ?int $chat = null): Response
    {
        $user = $request->user();

        abort_unless(Assistant::availableTo($user, $current_team), 404);

        $conversation = $chat ? AskConversation::of($user, $current_team)->whereKey($chat)->firstOrFail() : null;
        $messages = $conversation?->messages()->with('actions')->get() ?? collect();

        // Keep the original figures, but never resolve stale task IDs outside this workspace.
        $ids = $messages->flatMap(fn (AskMessage $message) => collect($message->reports)
            ->flatMap(fn (array $report) => array_values($report['taskIds'])))->unique();
        $active = $ids->isEmpty() ? [] : Task::query()->whereIntegerInRaw('id', $ids)
            ->whereHas('project', fn ($query) => $query->whereBelongsTo($current_team)->active())
            ->pluck('project_id', 'id')->all();

        return Inertia::render('ask', [
            // Without an API key the page explains itself instead of failing on send.
            'configured' => Assistant::configured(),
            'conversation' => $conversation ? [
                'id' => $conversation->id,
                'title' => $conversation->title,
                'turns' => $messages->map(fn (AskMessage $message) => [
                    'role' => $message->role,
                    'content' => $message->content,
                    'reports' => array_map(function (array $report) use ($active) {
                        $report['taskIds'] = array_filter($report['taskIds'], fn ($id, $key) => isset($active[$id]) && $active[$id] === ($report['projectIds'][explode('-', $key)[0]] ?? null), ARRAY_FILTER_USE_BOTH);

                        return $report;
                    }, $message->reports ?? []),
                    'actions' => $message->actions->map->toActionData(),
                ]),
                // Worked out afresh, so links follow tasks that have since moved or gone.
                'tasks' => (object) $assistant->taskLinks($user, $current_team, $messages->where('role', 'assistant')->implode('content', "\n")),
            ] : null,
            'recent' => AskConversation::of($user, $current_team)
                ->latest('updated_at')
                ->latest('id')
                ->limit(self::RECENT)
                ->get()
                ->map(fn (AskConversation $recent) => [
                    'id' => $recent->id,
                    'title' => $recent->title,
                    'updated_at' => $recent->updated_at?->toIso8601String(),
                ]),
        ]);
    }

    public function answer(Request $request, Team $current_team, Assistant $assistant): JsonResponse|StreamedResponse
    {
        $user = $request->user();

        abort_unless(Assistant::availableTo($user, $current_team), 404);
        abort_unless(Assistant::configured(), 503, 'Answers aren\'t set up on this server yet.');

        $validated = $request->validate([
            'question' => ['required', 'string', 'max:4000'],
            // The saved chat this continues; left out, a new one is started.
            'conversation' => ['nullable', 'integer'],
        ]);

        $conversation = isset($validated['conversation'])
            ? AskConversation::of($user, $current_team)->whereKey($validated['conversation'])->firstOrFail()
            : null;

        // Each question costs money, so a workspace gets so many a day.
        $allowance = 'ask:'.$current_team->id.':'.today()->toDateString();

        if (RateLimiter::tooManyAttempts($allowance, (int) config('services.anthropic.daily_questions'))) {
            return response()->json(['message' => 'This workspace has used up today\'s questions. They refresh tomorrow.'], 429);
        }

        RateLimiter::hit($allowance, 86400);

        $question = trim($validated['question']);

        // A chat is named after the question that opened it.
        $conversation ??= AskConversation::create([
            'team_id' => $current_team->id,
            'user_id' => $user->id,
            'title' => Str::limit(Str::squish($question), 80),
        ]);

        $conversation->messages()->create(['role' => 'user', 'content' => $question]);
        $conversation->touch();

        // Sent as it is written, so a long answer starts appearing at once.
        return response()->eventStream(function () use ($assistant, $user, $current_team, $conversation) {
            try {
                foreach ($assistant->answer($user, $current_team, $conversation) as $update) {
                    if ($update['event'] === 'done') {
                        $reply = $conversation->messages()->create([
                            'role' => 'assistant',
                            'content' => $update['data']['answer'],
                            'reports' => $update['data']['reports'] ?? null,
                        ]);
                        // The changes it proposed now belong to this reply.
                        $conversation->actions()->whereNull('ask_message_id')->update(['ask_message_id' => $reply->id]);
                        $conversation->touch();
                        $update['data']['conversation'] = $conversation->id;
                    }

                    yield new StreamedEvent(event: $update['event'], data: $update['data']);
                }
            } catch (Throwable $exception) {
                report($exception);

                // With no reply to show them under, its proposals go too.
                $conversation->actions()->whereNull('ask_message_id')->delete();

                yield new StreamedEvent(event: 'error', data: [
                    'message' => $exception instanceof RateLimitException
                        ? 'Too many questions are being asked right now. Try again in a minute.'
                        : 'The answer didn\'t come through. Try again in a moment.',
                    'conversation' => $conversation->id,
                ]);
            }
        }, ['X-Accel-Buffering' => 'no'], endStreamWith: null);
    }

    /**
     * Carries out a change the assistant proposed in one of this person's chats.
     */
    public function confirm(Request $request, Team $current_team, int $action, ConfirmAction $confirm): JsonResponse
    {
        return response()->json($confirm->handle($request->user(), $this->action($request, $current_team, $action))->toActionData());
    }

    /**
     * Turns a proposed change down, so it can no longer be confirmed.
     */
    public function dismiss(Request $request, Team $current_team, int $action): JsonResponse
    {
        $proposal = $this->action($request, $current_team, $action);

        // Only a waiting proposal can be cancelled; a finished one stays as it is.
        AskAction::whereKey($proposal->id)->where('status', AskAction::PENDING)->update(['status' => AskAction::DISMISSED]);

        return response()->json($proposal->refresh()->toActionData());
    }

    /**
     * A proposal from one of this person's own chats in this workspace.
     */
    private function action(Request $request, Team $team, int $id): AskAction
    {
        $user = $request->user();

        abort_unless(Assistant::availableTo($user, $team), 404);

        return AskAction::query()
            ->whereKey($id)
            ->whereIn('ask_conversation_id', AskConversation::of($user, $team)->select('id'))
            ->firstOrFail();
    }

    /**
     * Deletes one of this person's saved chats for good.
     */
    public function destroy(Request $request, Team $current_team, int $chat): RedirectResponse
    {
        $user = $request->user();

        abort_unless(Assistant::availableTo($user, $current_team), 404);

        AskConversation::of($user, $current_team)->whereKey($chat)->firstOrFail()->delete();

        return to_route('ask', $current_team);
    }
}
