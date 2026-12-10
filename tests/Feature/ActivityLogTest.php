<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Terminal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The activity log records what people and the terminal do. */
class ActivityLogTest extends TestCase
{
    use RefreshDatabase;

    private function actions(): array
    {
        return DB::table('activity_logs')->orderBy('id')->pluck('action')->all();
    }

    public function test_sign_ins_wrong_passwords_and_sign_outs_are_recorded(): void
    {
        $user = User::factory()->create(['email' => 'boss@example.com', 'password' => 'correct-horse', 'name' => 'Boss']);

        $this->post('/login', ['email' => 'boss@example.com', 'password' => 'wrong']);
        $this->post('/login', ['email' => 'boss@example.com', 'password' => 'correct-horse'])->assertRedirect('/');
        $this->post('/logout');

        $this->assertSame(['auth.failed', 'auth.login', 'auth.logout'], $this->actions());
        $failed = DB::table('activity_logs')->where('action', 'auth.failed')->first();
        $this->assertNull($failed->user_id);
        $this->assertStringContainsString('boss@example.com', $failed->description);
        $this->assertSame($user->id, (int) DB::table('activity_logs')->where('action', 'auth.login')->value('user_id'));
        $this->assertSame('127.0.0.1', DB::table('activity_logs')->where('action', 'auth.login')->value('ip'));
    }

    public function test_times_are_sri_lanka_time_whatever_the_server_clock(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-10 04:00:00', 'UTC'));
        $user = User::factory()->create(['email' => 'boss@example.com', 'password' => 'correct-horse']);

        $this->post('/login', ['email' => 'boss@example.com', 'password' => 'correct-horse']);

        $this->assertSame('Asia/Colombo', config('app.timezone'));
        $this->assertSame('2026-12-10 09:30:00', DB::table('activity_logs')->where('action', 'auth.login')->value('created_at'));
        $this->assertSame('+05:30', DB::selectOne('SELECT @@session.time_zone AS tz')->tz);
    }

    public function test_settings_changes_are_recorded_without_the_comm_key(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        app(Terminal::class)->saveSettings(['ip' => '192.168.1.5', 'port' => 4370, 'protocol' => 'tcp', 'timeout_sec' => 5, 'comm_key' => 0, 'mode' => 'direct', 'push_serials' => '']);

        $this->actingAs($admin)->put('/settings', [
            'ip' => '192.168.1.250', 'port' => 4370, 'protocol' => 'tcp', 'timeout_sec' => 5, 'comm_key' => 123456, 'mode' => 'direct',
        ])->assertRedirect('/settings');

        $log = DB::table('activity_logs')->where('action', 'settings.updated')->first();
        $details = json_decode($log->properties, true);
        $this->assertSame(['from' => '192.168.1.5', 'to' => '192.168.1.250'], $details['ip']);
        $this->assertSame('changed', $details['comm_key']);
        $this->assertStringNotContainsString('123456', $log->properties);
    }

    public function test_login_management_is_recorded(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post('/users', ['name' => 'Clerk', 'email' => 'clerk@example.com', 'role' => 'viewer', 'password' => 'password123']);
        $clerk = User::where('email', 'clerk@example.com')->first();
        $this->actingAs($admin)->put("/users/{$clerk->id}", ['role' => 'admin', 'password' => 'newpassword1']);
        $this->actingAs($admin)->delete("/users/{$clerk->id}");

        $this->assertSame(['user.created', 'user.updated', 'user.deleted'], $this->actions());
        $this->assertStringContainsString('role Viewer → Administrator, password reset', DB::table('activity_logs')->where('action', 'user.updated')->value('description'));
        $this->assertStringNotContainsString('newpassword1', (string) DB::table('activity_logs')->where('action', 'user.updated')->value('properties'));
    }

    public function test_an_unknown_terminal_is_recorded_once_and_a_new_terminal_connecting(): void
    {
        app(Terminal::class)->saveSettings(['ip' => '192.168.1.5', 'port' => 4370, 'mode' => 'push', 'push_serials' => 'TESTSN1']);

        $this->get('/iclock/getrequest?SN=INTRUDER')->assertForbidden();
        $this->get('/iclock/getrequest?SN=INTRUDER')->assertForbidden();
        $this->get('/iclock/cdata?SN=TESTSN1&options=all')->assertOk();

        $this->assertSame(['terminal.refused', 'terminal.online'], $this->actions());
        $this->assertSame(2, DB::table('activity_logs')->whereNull('user_id')->count());   // done by the system, not a person
    }

    public function test_only_administrators_can_see_the_log_and_filters_work(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Office Admin']);
        $viewer = User::factory()->create(['role' => 'viewer']);

        $this->actingAs($viewer)->get('/attendance/export');   // recorded under Exports
        $this->actingAs($viewer)->get('/activity')->assertForbidden();

        $this->actingAs($admin)->get('/activity')->assertOk()->assertSee('Downloaded all attendance punches as CSV');
        $this->actingAs($admin)->get('/activity?category=auth')->assertOk()->assertDontSee('Downloaded all attendance punches');
        $this->actingAs($admin)->get('/activity/export')->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
    }
}
