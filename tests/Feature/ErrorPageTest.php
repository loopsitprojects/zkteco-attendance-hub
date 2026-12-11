<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Friendly error pages instead of Laravel's defaults. */
class ErrorPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_unknown_pages_show_the_custom_404(): void
    {
        $this->get('/no-such-page')->assertNotFound()->assertSee('Page not found')->assertSee('Go to Overview');
    }

    public function test_viewers_see_the_custom_403_on_admin_pages(): void
    {
        $viewer = User::factory()->create(['role' => 'viewer']);

        $this->actingAs($viewer)->get('/settings')->assertForbidden()->assertSee('You don’t have access');
    }

    public function test_server_errors_show_the_custom_500_without_details(): void
    {
        config(['app.debug' => false]);
        Route::get('/_boom', fn () => throw new \RuntimeException('secret detail'));

        $this->get('/_boom')->assertStatus(500)->assertSee('Something went wrong')->assertDontSee('secret detail');
    }

    public function test_api_clients_still_get_json(): void
    {
        $this->getJson('/no-such-page')->assertNotFound()->assertJsonStructure(['message']);
    }
}
