<?php

namespace App\Http\Controllers;

use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\RateLimitException;
use App\Assistant\Assistant;
use App\Models\Team;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The page where people put questions about the workspace's projects and
 * tasks, and the endpoint that answers them. Part of the Ask module.
 */
class AskController extends Controller
{
    public function show(Request $request, Team $current_team): Response
    {
        abort_unless(Assistant::availableTo($request->user(), $current_team), 404);

        return Inertia::render('ask', [
            // Without an API key the page explains itself instead of failing on send.
            'configured' => Assistant::configured(),
        ]);
    }

    public function answer(Request $request, Team $current_team, Assistant $assistant): JsonResponse
    {
        abort_unless(Assistant::availableTo($request->user(), $current_team), 404);
        abort_unless(Assistant::configured(), 503, 'Answers aren\'t set up on this server yet.');

        // The conversation so far, as plain text turns, ending with the new question.
        $validated = $request->validate([
            'messages' => ['required', 'array', 'min:1', 'max:30'],
            'messages.*.role' => ['required', Rule::in(['user', 'assistant'])],
            'messages.*.content' => ['required', 'string', 'max:6000'],
        ]);

        abort_unless(last($validated['messages'])['role'] === 'user', 422, 'The last message must be a question.');

        // Each question costs money, so a workspace gets so many a day.
        $allowance = 'ask:'.$current_team->id.':'.today()->toDateString();

        if (RateLimiter::tooManyAttempts($allowance, (int) config('services.anthropic.daily_questions'))) {
            return response()->json(['message' => 'This workspace has used up today\'s questions. They refresh tomorrow.'], 429);
        }

        RateLimiter::hit($allowance, 86400);

        try {
            return response()->json($assistant->answer($request->user(), $current_team, $validated['messages']));
        } catch (RateLimitException $exception) {
            report($exception);

            return response()->json(['message' => 'Too many questions are being asked right now. Try again in a minute.'], 503);
        } catch (APIException $exception) {
            report($exception);

            return response()->json(['message' => 'The answer didn\'t come through. Try again in a moment.'], 502);
        }
    }
}
