<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Webhook;
use App\Services\Terminal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_admins_can_manage_webhooks(): void
    {
        $this->get('/webhooks')->assertRedirect('/login');
        $this->post('/webhooks')->assertRedirect('/login');

        $viewer = User::factory()->create(['role' => 'viewer']);
        $this->actingAs($viewer)->get('/webhooks')->assertForbidden();
        $this->actingAs($viewer)->post('/webhooks', [])->assertForbidden();
    }

    public function test_admin_can_create_edit_test_and_delete_webhooks_with_selected_fields(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        Http::fake(['https://hooks.example.com/*' => Http::response(['ok' => true], 200)]);

        $create = $this->actingAs($admin)->post('/webhooks', [
            'name' => 'HR API',
            'url' => 'https://hooks.example.com/attendance',
            'secret' => 'top-secret',
            'events' => ['punch.received'],
            'fields' => ['user_id', 'punch_time'],
            'active' => '1',
        ]);
        $create->assertSessionHasNoErrors()->assertSessionHas('success');

        $webhook = Webhook::first();
        $this->assertNotNull($webhook);
        $this->assertSame(['punch.received'], $webhook->events);
        $this->assertSame(['user_id', 'punch_time'], $webhook->fields);
        $this->assertTrue($webhook->active);

        $this->actingAs($admin)->get('/webhooks')
            ->assertOk()
            ->assertSee('HR API')
            ->assertSee('https://hooks.example.com/attendance');

        // Send test delivery and verify only selected fields were sent + HMAC header
        $testRes = $this->actingAs($admin)->postJson("/webhooks/{$webhook->id}/test");
        $testRes->assertOk()->assertJson(['success' => true, 'status_code' => 200]);

        Http::assertSent(function ($req) {
            $body = json_decode($req->body(), true);
            $expectedSig = 'sha256='.hash_hmac('sha256', $req->body(), 'top-secret');

            return $req->url() === 'https://hooks.example.com/attendance'
                && $req->header('X-Webhook-Signature')[0] === $expectedSig
                && $body['event'] === 'punch.received'
                && array_keys($body['data'][0]) === ['user_id', 'punch_time'];
        });

        // Update fields and pause webhook
        $this->actingAs($admin)->put("/webhooks/{$webhook->id}", [
            'name' => 'HR API v2',
            'url' => 'https://hooks.example.com/v2',
            'secret' => '',
            'events' => ['employee.updated'],
            'fields' => ['user_id', 'employee_name', 'card'],
        ])->assertSessionHasNoErrors();

        $webhook->refresh();
        $this->assertSame('HR API v2', $webhook->name);
        $this->assertFalse($webhook->active);
        $this->assertNull($webhook->secret);
        $this->assertSame(['user_id', 'employee_name', 'card'], $webhook->fields);

        // Delete webhook
        $this->actingAs($admin)->delete("/webhooks/{$webhook->id}")->assertSessionHas('success');
        $this->assertDatabaseCount('webhooks', 0);
    }

    public function test_adms_punch_and_employee_pushes_fire_matching_webhooks_once_with_chosen_fields(): void
    {
        app(Terminal::class)->saveSettings(['ip' => '192.168.1.5', 'port' => 4370, 'mode' => 'push', 'push_serials' => 'TESTSN1']);

        $punchHook = Webhook::create([
            'name' => 'Punch Feed',
            'url' => 'https://hooks.example.com/punches',
            'events' => ['punch.received'],
            'fields' => ['user_id', 'punch_state', 'punch_time', 'device_serial'],
            'active' => true,
        ]);

        $pausedHook = Webhook::create([
            'name' => 'Paused Hook',
            'url' => 'https://hooks.example.com/paused',
            'events' => ['punch.received'],
            'fields' => ['user_id'],
            'active' => false,
        ]);

        $empHook = Webhook::create([
            'name' => 'Employee Feed',
            'url' => 'https://hooks.example.com/employees',
            'events' => ['employee.updated'],
            'fields' => ['user_id', 'employee_name'],
            'active' => true,
        ]);

        Http::fake(['https://hooks.example.com/*' => Http::response('accepted', 202)]);

        // 1. Push new employee
        $this->call('POST', '/iclock/cdata?SN=TESTSN1&table=OPERLOG', [], [], [], [],
            "USER PIN=207\tName=Kavindi\tPri=0\tCard=12345\tGrp=1\n"
        )->assertOk();

        Http::assertSentCount(1);
        Http::assertSent(function ($req) {
            $body = json_decode($req->body(), true);

            return $req->url() === 'https://hooks.example.com/employees'
                && $body['event'] === 'employee.updated'
                && $body['data'] === [['user_id' => '207', 'employee_name' => 'Kavindi']];
        });

        // 2. Push new punch
        $this->call('POST', '/iclock/cdata?SN=TESTSN1&table=ATTLOG', [], [], [], [],
            "207\t2026-12-01 09:30:00\t0\t1\n"
        )->assertOk();

        Http::assertSentCount(2);
        Http::assertSent(function ($req) {
            $body = json_decode($req->body(), true);

            return $req->url() === 'https://hooks.example.com/punches'
                && $body['event'] === 'punch.received'
                && $body['data'] === [[
                    'user_id' => '207',
                    'punch_state' => 'CHECK IN',
                    'punch_time' => '2026-12-01 09:30:00',
                    'device_serial' => 'TESTSN1',
                ]];
        });

        // Paused hook never called
        Http::assertNotSent(fn ($req) => $req->url() === 'https://hooks.example.com/paused');

        // 3. Re-sending exact same punch & employee does not duplicate webhooks
        $this->call('POST', '/iclock/cdata?SN=TESTSN1&table=ATTLOG', [], [], [], [],
            "207\t2026-12-01 09:30:00\t0\t1\n"
        )->assertOk();
        $this->call('POST', '/iclock/cdata?SN=TESTSN1&table=OPERLOG', [], [], [], [],
            "USER PIN=207\tName=Kavindi\tPri=0\tCard=12345\tGrp=1\n"
        )->assertOk();

        Http::assertSentCount(2);

        $this->assertSame(202, $punchHook->fresh()->last_status_code);
        $this->assertSame(1, $punchHook->deliveries()->count());
        $this->assertSame(0, $pausedHook->deliveries()->count());
        $this->assertSame(1, $empHook->deliveries()->count());
    }

    public function test_synced_punches_and_failed_deliveries_are_recorded(): void
    {
        $syncHook = Webhook::create([
            'name' => 'Sync Hook',
            'url' => 'https://hooks.example.com/sync',
            'events' => ['attendance.synced'],
            'fields' => ['user_id', 'punch_time', 'source'],
            'active' => true,
        ]);

        Http::fake(['https://hooks.example.com/*' => Http::response('server error', 500)]);

        $inserted = [];
        app(\App\Services\AttendanceStore::class)->saveLogs(
            [[1, '207', 1, '2026-12-01 09:05:00', 0]],
            ['207' => 'Kavindi'],
            $inserted
        );
        $this->assertCount(1, $inserted);

        app(\App\Services\WebhookDispatcher::class)->dispatch('attendance.synced', $inserted);

        $syncHook->refresh();
        $this->assertSame(500, $syncHook->last_status_code);
        $this->assertSame('HTTP 500', $syncHook->last_error);
        $delivery = $syncHook->deliveries()->first();
        $this->assertNotNull($delivery);
        $this->assertFalse($delivery->success);
        $this->assertSame('attendance.synced', $delivery->event);
    }

    public function test_daily_summary_fields_are_pushed_for_employee_punches_and_monthly_report(): void
    {
        app(Terminal::class)->saveSettings(['ip' => '192.168.1.5', 'port' => 4370, 'mode' => 'push', 'push_serials' => 'TESTSN1']);

        $admin = User::factory()->create(['role' => 'admin']);
        $viewer = User::factory()->create(['role' => 'viewer']);

        \Illuminate\Support\Facades\DB::table('employees')->insert([
            'user_id' => '000207',
            'name' => 'Kavindi Witharana',
            'role' => 0,
            'on_device' => true,
        ]);

        Webhook::create([
            'name' => 'Daily Summary Hook',
            'url' => 'https://hooks.example.com/daily',
            'events' => ['punch.received', 'attendance.report'],
            'fields' => Webhook::DEFAULT_FIELDS,
            'active' => true,
        ]);

        Http::fake(['https://hooks.example.com/*' => Http::response('ok', 200)]);

        // Two punches in one upload for 2026-10-01 => deduplicated into 1 daily summary row with In, Out & Late
        $this->call('POST', '/iclock/cdata?SN=TESTSN1&table=ATTLOG', [], [], [], [],
            "000207\t2026-10-01 09:30:00\t0\t1\n000207\t2026-10-01 16:53:00\t1\t1\n"
        )->assertOk();

        Http::assertSentCount(1);
        Http::assertSent(function ($req) {
            $body = json_decode($req->body(), true);

            return $body['event'] === 'punch.received'
                && $body['count'] === 1
                && $body['data'] === [[
                    'user_id' => '000207',
                    'employee_name' => 'Kavindi Witharana',
                    'date' => '01/10/2026',
                    'day' => 'Working Day',
                    'pr_ab' => 'Pr',
                    'in' => '09:30',
                    'out' => '16:53',
                    'in_2' => '00:00',
                    'out_2' => '00:00',
                    'late' => '00:07',
                ]];
        });

        // Viewers cannot push reports manually
        $this->actingAs($viewer)->post('/reports/push', ['month' => '2026-10'])->assertForbidden();

        // Admin pushes October 2026 monthly report for employee 000207
        $this->actingAs($admin)->post('/reports/push', [
            'filtered' => '1',
            'month' => '2026-10',
            'user_id' => '000207',
            'late_after' => '09:30',
            'early_out_before' => '17:00',
        ])->assertSessionHas('success');

        Http::assertSentCount(2);
        Http::assertSent(function ($req) {
            $body = json_decode($req->body(), true);

            return $body['event'] === 'attendance.report'
                && $body['count'] === 31
                && $body['data'][0]['user_id'] === '000207'
                && $body['data'][0]['employee_name'] === 'Kavindi Witharana'
                && $body['data'][0]['date'] === '01/10/2026'
                && $body['data'][0]['late'] === '00:07'
                && ! array_key_exists('shift', $body['data'][0])
                && ! array_key_exists('leave_type', $body['data'][0])
                && ! array_key_exists('leave_amount', $body['data'][0]);
        });
    }
}
