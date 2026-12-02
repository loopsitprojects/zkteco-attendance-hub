<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ApiPullTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_endpoints_require_a_valid_token(): void
    {
        $this->getJson('/api/employees')->assertStatus(401);
        $this->getJson('/api/attendance')->assertStatus(401);
        $this->getJson('/api/attendance/summary')->assertStatus(401);

        $this->withHeader('Authorization', 'Bearer invalid-token')
            ->getJson('/api/employees')
            ->assertStatus(401);
    }

    public function test_admins_can_issue_and_revoke_api_tokens(): void
    {
        $viewer = User::factory()->create(['role' => 'viewer']);
        $this->actingAs($viewer)->post('/webhooks/tokens', ['token_name' => 'ERP'])->assertForbidden();

        $admin = User::factory()->create(['role' => 'admin']);
        $res = $this->actingAs($admin)->post('/webhooks/tokens', ['token_name' => 'ERP Pull Sync']);
        $res->assertSessionHas('new_api_token');

        $plain = session('new_api_token');
        $this->assertStringStartsWith('zk_', $plain);
        $token = ApiToken::first();
        $this->assertNotNull($token);

        $this->withHeader('Authorization', "Bearer {$plain}")
            ->getJson('/api/employees')
            ->assertOk();

        $this->actingAs($admin)->delete("/webhooks/tokens/{$token->id}")->assertSessionHas('success');
        $this->assertDatabaseCount('api_tokens', 0);

        $this->withHeader('Authorization', "Bearer {$plain}")
            ->getJson('/api/employees')
            ->assertStatus(401);
    }

    public function test_employees_attendance_and_summary_get_endpoints_return_filtered_data(): void
    {
        [, $plain] = ApiToken::issue('Integration');

        DB::table('employees')->insert([
            [
                'user_id' => '000207',
                'device_uid' => 1,
                'name' => 'Kavindi Witharana',
                'role' => 0,
                'card' => '12345',
                'group_name' => '1',
                'on_device' => true,
                'updated_at' => '2026-10-01 08:00:00',
            ],
            [
                'user_id' => '000208',
                'device_uid' => 2,
                'name' => 'Micaiah Fernando',
                'role' => 14,
                'card' => '0',
                'group_name' => '1',
                'on_device' => false,
                'updated_at' => '2026-10-01 08:00:00',
            ],
        ]);

        DB::table('attendance_logs')->insert([
            [
                'user_id' => '000207',
                'employee_name' => 'Kavindi Witharana',
                'punch_state' => 'CHECK IN',
                'verify_type' => 'Fingerprint',
                'raw_status' => 1,
                'raw_punch' => 0,
                'punch_time' => '2026-10-01 09:30:00',
                'source' => 'push',
                'created_at' => '2026-10-01 09:30:01',
            ],
            [
                'user_id' => '000207',
                'employee_name' => 'Kavindi Witharana',
                'punch_state' => 'CHECK OUT',
                'verify_type' => 'Fingerprint',
                'raw_status' => 1,
                'raw_punch' => 1,
                'punch_time' => '2026-10-01 16:53:00',
                'source' => 'push',
                'created_at' => '2026-10-01 16:53:01',
            ],
            [
                'user_id' => '000208',
                'employee_name' => 'Micaiah Fernando',
                'punch_state' => 'CHECK IN',
                'verify_type' => 'Card',
                'raw_status' => 3,
                'raw_punch' => 0,
                'punch_time' => '2026-10-02 09:00:00',
                'source' => 'device',
                'created_at' => '2026-10-02 09:05:00',
            ],
        ]);

        // 1. GET /api/employees (Bearer & X-API-Key)
        $empRes = $this->withHeader('X-API-Key', $plain)
            ->getJson('/api/employees?on_device=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.user_id', '000207')
            ->assertJsonPath('data.0.name', 'Kavindi Witharana');
        $this->assertTrue($empRes->json('data.0.on_device'));

        // 2. GET /api/attendance with date range + cursor (since_id)
        $attPage = $this->withHeader('Authorization', "Bearer {$plain}")
            ->getJson('/api/attendance?from=2026-10-01&to=2026-10-01')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        $maxId = $attPage->json('meta.max_id');
        $this->assertNotNull($maxId);

        $this->withHeader('Authorization', "Bearer {$plain}")
            ->getJson("/api/attendance?since_id={$maxId}")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.user_id', '000208');

        // 3. GET /api/attendance/summary returns summarized daily table without Shift/Leave
        $sum = $this->withHeader('Authorization', "Bearer {$plain}")
            ->getJson('/api/attendance/summary?month=2026-10&user_id=000207')
            ->assertOk()
            ->assertJsonPath('month', '2026-10')
            ->assertJsonPath('data.0.user_id', '000207')
            ->assertJsonPath('data.0.employee_name', 'Kavindi Witharana')
            ->assertJsonPath('data.0.days.0.date', '01/10/2026')
            ->assertJsonPath('data.0.days.0.day', 'Working Day')
            ->assertJsonPath('data.0.days.0.pr_ab', 'Pr')
            ->assertJsonPath('data.0.days.0.in', '09:30')
            ->assertJsonPath('data.0.days.0.out', '16:53')
            ->assertJsonPath('data.0.days.0.late', '00:07');

        $day0 = $sum->json('data.0.days.0');
        $this->assertArrayNotHasKey('shift', $day0);
        $this->assertArrayNotHasKey('leave_type', $day0);
        $this->assertArrayNotHasKey('leave_amount', $day0);

        // 4. Custom date range on summary endpoint
        $rangeSum = $this->withHeader('Authorization', "Bearer {$plain}")
            ->getJson('/api/attendance/summary?from=2026-10-01&to=2026-10-03&user_id=000207')
            ->assertOk()
            ->assertJsonPath('period', '01/10/2026 - 03/10/2026');
        $this->assertCount(3, $rangeSum->json('data.0.days'));
    }
}
