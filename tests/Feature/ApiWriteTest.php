<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ApiWriteTest extends TestCase
{
    use RefreshDatabase;

    private function token(bool $canWrite): string
    {
        return ApiToken::issue('Payroll', $canWrite)[1];
    }

    public function test_read_only_tokens_cannot_change_anything(): void
    {
        $plain = $this->token(false);
        $h = ['Authorization' => "Bearer {$plain}"];

        $this->withHeaders($h)->getJson('/api/employees')->assertOk();
        $this->withHeaders($h)->postJson('/api/employees', ['user_id' => '301', 'name' => 'A'])->assertStatus(403)
            ->assertJsonPath('message', 'This token is read-only. An administrator can turn on write access under Webhooks & API.');
        $this->withHeaders($h)->getJson('/api/webhooks')->assertStatus(403);
        $this->flushHeaders()->postJson('/api/employees', ['user_id' => '301', 'name' => 'A'])->assertStatus(401);
        $this->assertDatabaseCount('employees', 0);
    }

    public function test_write_tokens_add_rename_and_delete_employees(): void
    {
        $h = ['Authorization' => 'Bearer '.$this->token(true)];

        $this->withHeaders($h)->postJson('/api/employees', ['user_id' => '301', 'name' => 'Nimal  Perera'])
            ->assertCreated()->assertJsonPath('data.status', 'added')->assertJsonPath('data.name', 'Nimal Perera');
        $this->withHeaders($h)->postJson('/api/employees', ['user_id' => '301', 'name' => 'Nimal Perera Jr'])
            ->assertOk()->assertJsonPath('data.status', 'renamed');
        $this->withHeaders($h)->postJson('/api/employees', ['user_id' => 'bad id!', 'name' => 'x'])->assertStatus(422)->assertJsonValidationErrors('user_id');

        $this->assertDatabaseHas('activity_logs', ['action' => 'employee.renamed', 'user_name' => 'API: Payroll']);

        DB::table('attendance_logs')->insert(['user_id' => '301', 'punch_state' => 'CHECK IN', 'punch_time' => '2026-12-01 09:00:00', 'source' => 'device']);
        $this->withHeaders($h)->deleteJson('/api/employees/301')->assertOk()->assertJsonPath('data.punches', 1)->assertJsonPath('data.punches_deleted', false);
        $this->withHeaders($h)->deleteJson('/api/employees/301')->assertNotFound();
        $this->assertDatabaseCount('attendance_logs', 1);
    }

    public function test_write_tokens_edit_in_and_out_times(): void
    {
        $this->travelTo('2026-12-10 15:00:00');
        $h = ['Authorization' => 'Bearer '.$this->token(true)];
        DB::table('employees')->insert(['user_id' => '302', 'name' => 'Sahan', 'role' => 0, 'on_device' => true]);
        DB::table('attendance_logs')->insert(['user_id' => '302', 'punch_state' => 'CHECK IN', 'punch_time' => '2026-12-01 09:40:00', 'source' => 'device']);

        $this->withHeaders($h)->putJson('/api/attendance/day', ['user_id' => '302', 'date' => '2026-12-01', 'in' => '09:00', 'out' => '17:00', 'reason' => 'Approved by HR'])
            ->assertOk()->assertJsonPath('data.changed', true)
            ->assertJsonPath('data.before.in', '09:40')->assertJsonPath('data.after.out', '17:00');

        $this->withHeaders($h)->putJson('/api/attendance/day', ['user_id' => '302', 'date' => '2026-12-01', 'in' => '17:00', 'out' => '09:00', 'reason' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors('out');
        $this->withHeaders($h)->putJson('/api/attendance/day', ['user_id' => '302', 'date' => '2026-12-01', 'in' => '09:00'])
            ->assertStatus(422)->assertJsonValidationErrors('reason');

        $log = DB::table('activity_logs')->where('action', 'attendance.edited')->first();
        $this->assertSame('API: Payroll', $log->user_name);
    }

    public function test_write_tokens_turn_webhooks_on_and_off(): void
    {
        $h = ['Authorization' => 'Bearer '.$this->token(true)];
        $hook = Webhook::create(['name' => 'Payroll', 'url' => 'https://example.com/hook?key=secret', 'secret' => 's', 'events' => ['punch.received'], 'fields' => [], 'active' => true]);

        $this->withHeaders($h)->getJson('/api/webhooks')->assertOk()
            ->assertJsonPath('data.0.active', true)->assertJsonMissingPath('data.0.url')->assertJsonMissingPath('data.0.secret');

        $this->withHeaders($h)->patchJson("/api/webhooks/{$hook->id}", ['active' => false])->assertOk()->assertJsonPath('data.active', false);
        $this->assertFalse($hook->fresh()->active);
        $this->assertDatabaseHas('activity_logs', ['description' => 'Turned off the webhook "Payroll"', 'user_name' => 'API: Payroll']);

        $this->withHeaders($h)->patchJson("/api/webhooks/{$hook->id}", [])->assertStatus(422);
        $this->withHeaders($h)->patchJson('/api/webhooks/999', ['active' => true])->assertNotFound();
    }

    public function test_admins_choose_and_change_write_access(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post('/webhooks/tokens', ['token_name' => 'HR', 'can_write' => '1'])->assertSessionHas('new_api_token');
        $token = ApiToken::first();
        $this->assertTrue($token->can_write);

        $this->actingAs($admin)->get('/webhooks')->assertOk()->assertSee('Read &amp; write', false)->assertSee('Make read only');

        $this->actingAs($admin)->patch("/webhooks/tokens/{$token->id}", ['can_write' => '0'])->assertSessionHas('success');
        $this->assertFalse($token->fresh()->can_write);
        $this->assertDatabaseHas('activity_logs', ['action' => 'api_token.updated']);

        $viewer = User::factory()->create(['role' => 'viewer']);
        $this->actingAs($viewer)->patch("/webhooks/tokens/{$token->id}", ['can_write' => '1'])->assertForbidden();
        $this->assertFalse($token->fresh()->can_write);
    }
}
