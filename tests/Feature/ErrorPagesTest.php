<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use RuntimeException;
use Tests\TestCase;

class ErrorPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('web')->group(function () {
            Route::get('_errors/forbidden', fn () => abort(403));
            Route::get('_errors/broken', fn () => throw new RuntimeException('Broken.'));
            Route::get('_errors/maintenance', fn () => abort(503));
            Route::get('_errors/teapot', fn () => abort(418));
            Route::post('_errors/expired', fn () => throw new TokenMismatchException);
        });
    }

    public function test_an_unknown_address_shows_the_not_found_page()
    {
        $this->get('/nothing/to/see/here')
            ->assertNotFound()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('error')->where('status', 404));
    }

    public function test_signed_in_users_see_the_not_found_page_too()
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('projects.show', ['current_team' => $user->currentTeam, 'project' => 999]))
            ->assertNotFound()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('error')->where('status', 404));
    }

    public function test_a_forbidden_page_shows_the_no_access_page()
    {
        $this->get('_errors/forbidden')
            ->assertForbidden()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('error')->where('status', 403));
    }

    public function test_maintenance_shows_the_maintenance_page()
    {
        $this->get('_errors/maintenance')
            ->assertServiceUnavailable()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('error')->where('status', 503));
    }

    public function test_a_server_error_shows_the_error_page_without_details()
    {
        config(['app.debug' => false]);

        $this->get('_errors/broken')
            ->assertInternalServerError()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('error')->where('status', 500))
            ->assertDontSee('Broken.');
    }

    public function test_a_server_error_keeps_the_debug_page_while_debugging()
    {
        config(['app.debug' => true]);

        $this->get('_errors/broken')
            ->assertInternalServerError()
            ->assertSee('Broken.');
    }

    public function test_other_error_codes_are_left_alone()
    {
        config(['app.debug' => false]);

        // The framework's own plain page titles itself this way.
        $this->get('_errors/teapot')
            ->assertStatus(418)
            ->assertSee('An Error Occurred: I\'m a teapot', false);
    }

    public function test_an_expired_page_goes_back_with_a_message()
    {
        $this->from('/login')
            ->post('_errors/expired')
            ->assertRedirect('/login')
            ->assertInertiaFlash('toast', ['type' => 'error', 'message' => 'The page expired. Please try again.']);
    }

    public function test_the_api_keeps_its_json_errors()
    {
        $this->get('/api/v1/nothing')
            ->assertNotFound()
            ->assertJsonStructure(['message']);
    }
}
