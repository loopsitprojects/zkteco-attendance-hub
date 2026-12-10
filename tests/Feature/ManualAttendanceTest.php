<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Webhook;
use App\Services\AttendanceStore;
use App\Services\MonthlyReportBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Administrators changing a person's In / Out times by hand. */
class ManualAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'name' => 'Office Admin']);
        $store = app(AttendanceStore::class);
        $store->saveEmployee('5501', 'Sakina', 0, '0', '1');
        // The terminal recorded a late arrival and a departure
        $store->savePushedPunches([['5501', '2026-12-01 09:45:12', 0, 1], ['5501', '2026-12-01 17:10:03', 0, 1]]);
    }

    private function edit(array $values)
    {
        return $this->actingAs($this->admin)->from('/reports')->put('/attendance/day', $values + [
            'user_id' => '5501', 'date' => '2026-12-01', 'reason' => 'Arrived on time, terminal was busy',
        ]);
    }

    private function times(): array
    {
        return DB::table('attendance_logs')->where('user_id', '5501')->orderBy('punch_time')
            ->get(['punch_time', 'source', 'punch_state'])
            ->map(fn ($r) => substr($r->punch_time, 11)." {$r->source} {$r->punch_state}")->all();
    }

    public function test_changing_the_in_time_keeps_the_rest_and_is_logged(): void
    {
        $this->edit(['in' => '09:00', 'out' => '17:10'])->assertRedirect('/reports')->assertSessionHas('success');

        $this->assertSame(['09:00:00 manual CHECK IN', '17:10:03 push CHECK OUT'], $this->times());

        $row = app(MonthlyReportBuilder::class)->build('2026-12', '5501', '09:30', '17:00')['employees'][0]['rows'][0];
        $this->assertSame(['09:00', '17:10', true], [$row['in'], $row['out'], $row['edited']]);
        $this->assertSame('00:00', $row['late']);

        $log = DB::table('activity_logs')->where('action', 'attendance.edited')->first();
        $this->assertSame('Office Admin', $log->user_name);
        $this->assertStringContainsString('In 09:45 → 09:00', $log->description);
        $details = json_decode($log->properties, true);
        $this->assertSame('Arrived on time, terminal was busy', $details['reason']);
        $this->assertSame('09:45', $details['before']['in']);
    }

    public function test_the_terminal_cannot_bring_back_a_punch_that_was_replaced(): void
    {
        $this->edit(['in' => '09:00', 'out' => '17:10']);

        // The terminal re-sends its whole log, and a direct-mode sync downloads it again
        app(AttendanceStore::class)->savePushedPunches([['5501', '2026-12-01 09:45:12', 0, 1]]);
        app(AttendanceStore::class)->saveLogs([[1, '5501', 1, '2026-12-01 09:45:12', 255]], []);

        $this->assertSame(['09:00:00 manual CHECK IN', '17:10:03 push CHECK OUT'], $this->times());
    }

    public function test_emptying_every_box_marks_the_day_absent(): void
    {
        $this->edit([])->assertSessionHas('success');

        $this->assertSame([], $this->times());
        $row = app(MonthlyReportBuilder::class)->build('2026-12', '5501')['employees'][0]['rows'][0];
        $this->assertSame('Ab', $row['pr_ab']);
    }

    public function test_adding_a_missing_out_and_a_second_shift(): void
    {
        $this->edit(['in' => '09:45', 'out' => '13:00', 'in_2' => '14:00', 'out_2' => '17:10'])->assertSessionHas('success');

        $row = app(MonthlyReportBuilder::class)->build('2026-12', '5501')['employees'][0]['rows'][0];
        $this->assertSame(['09:45', '13:00', '14:00', '17:10'], [$row['in'], $row['out'], $row['in_2'], $row['out_2']]);
    }

    public function test_times_must_be_in_order_without_gaps_and_need_a_reason(): void
    {
        $this->edit(['out' => '17:00'])->assertSessionHasErrors(['out' => 'Fill in In before Out.']);
        $this->edit(['in' => '17:00', 'out' => '09:00'])->assertSessionHasErrors(['out' => 'Out must be later than 17:00.']);
        $this->actingAs($this->admin)->put('/attendance/day', ['user_id' => '5501', 'date' => '2026-12-01', 'in' => '09:00'])->assertSessionHasErrors('reason');
        $this->edit(['in' => '09:00', 'user_id' => 'NOBODY'])->assertSessionHasErrors('user_id');

        $this->assertSame(['09:45:12 push CHECK IN', '17:10:03 push CHECK OUT'], $this->times());
    }

    public function test_the_editor_shows_the_saved_punches(): void
    {
        $this->actingAs($this->admin)->getJson('/attendance/day?user_id=5501&date=2026-12-01')
            ->assertOk()
            ->assertJsonPath('fields.in', '09:45')
            ->assertJsonPath('fields.out', '17:10')
            ->assertJsonPath('punches.0.source', 'push');
    }

    public function test_integrations_receive_the_corrected_day(): void
    {
        Http::fake(['https://payroll.example.com/*' => Http::response(['ok' => true])]);
        Webhook::create([
            'name' => 'Payroll', 'url' => 'https://payroll.example.com/hook', 'active' => true, 'events' => ['attendance.edited'],
            'fields' => ['user_id', 'date', 'pr_ab', 'in', 'out', 'late', 'punch_times', 'previous', 'reason', 'edited_by'],
        ]);
        Webhook::create([
            'name' => 'Punches only', 'url' => 'https://payroll.example.com/punches', 'active' => true, 'events' => ['punch.received'], 'fields' => ['user_id'],
        ]);

        $this->edit(['in' => '09:00', 'out' => '17:10']);

        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $body = $request->data();
            $day = $body['data'][0];

            return $request->url() === 'https://payroll.example.com/hook'
                && $body['event'] === 'attendance.edited'
                && $day == [
                    'user_id' => '5501', 'date' => '01/12/2026', 'pr_ab' => 'Pr', 'in' => '09:00', 'out' => '17:10', 'late' => '00:00',
                    'punch_times' => ['09:00', '17:10'],
                    'previous' => ['in' => '09:45', 'out' => '17:10', 'in_2' => '', 'out_2' => ''],
                    'reason' => 'Arrived on time, terminal was busy', 'edited_by' => 'Office Admin',
                ];
        });
    }

    public function test_viewers_cannot_edit_times(): void
    {
        $viewer = User::factory()->create(['role' => 'viewer']);

        $this->actingAs($viewer)->put('/attendance/day', ['user_id' => '5501', 'date' => '2026-12-01', 'in' => '08:00', 'reason' => 'x'])->assertForbidden();
        $this->actingAs($viewer)->get('/attendance/day?user_id=5501&date=2026-12-01')->assertForbidden();
        $this->actingAs($viewer)->get('/reports?month=2026-12')->assertOk()->assertDontSee('openEditDay(', false);
        $this->actingAs($this->admin)->get('/reports?month=2026-12')->assertOk()->assertSee('openEditDay(', false);
    }
}
