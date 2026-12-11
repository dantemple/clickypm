<?php

namespace App\Providers;

use Anthropic\Client as AnthropicClient;
use App\Models\User;
use App\Support\LiveUpdates;
use Carbon\CarbonImmutable;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Inertia\ExceptionResponse;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(LiveUpdates::class);

        // A slow answer is cut off rather than left to hold a worker.
        $this->app->bind(AnthropicClient::class, fn () => new AnthropicClient(
            apiKey: (string) config('services.anthropic.key'),
            requestOptions: [
                'transporter' => new GuzzleClient(['timeout' => 90]),
                // Answers are streamed: wait so long for one to start, and so long between pieces.
                'streamingTransporter' => new GuzzleClient(['stream' => true, 'timeout' => 60, 'read_timeout' => 60]),
            ],
        ));

        // Broadcast once per request or command, after the work is done.
        $this->app->terminating(fn () => $this->app->make(LiveUpdates::class)->flush());

        // Memberships are cached for a request at a time; see HasTeams.
        $this->app->terminating(fn () => User::flushMembershipCache());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureErrorPages();

        // Each account gets its own allowance; unauthenticated calls share one per address.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->user('sanctum')?->id ?: $request->ip()));

        // Long-running queue workers never "terminate", so flush after each job.
        Queue::after(function () {
            $this->app->make(LiveUpdates::class)->flush();
            User::flushMembershipCache();
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    /**
     * Show errors inside the app's own design instead of the framework's
     * plain pages. The API and other JSON callers keep their JSON errors.
     */
    protected function configureErrorPages(): void
    {
        Inertia::handleExceptionsUsing(function (ExceptionResponse $response): ExceptionResponse|Response|null {
            $request = $response->request;
            $status = $response->statusCode();

            if ($request->is('api/*') || $request->expectsJson()) {
                return null;
            }

            // The form's security token outlived the session (a tab left open
            // overnight). Going back gives the page a fresh one.
            if ($status === 419) {
                Inertia::flash('toast', ['type' => 'error', 'message' => __('The page expired. Please try again.')]);

                return back();
            }

            if (! in_array($status, [403, 404, 500, 503], true)) {
                return null;
            }

            // While debugging, the stack trace is more use than a polite page.
            if ($status === 500 && config('app.debug')) {
                return null;
            }

            return $response->render('error', ['status' => $status]);
        });
    }
}
