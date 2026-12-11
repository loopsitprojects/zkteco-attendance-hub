<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AttendanceStore;
use App\Services\MonthlyReportBuilder;
use App\Services\WorkDay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WorkDayTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin']);
        DB::table('employees')->insert(['user_id' => '7701', 'name' => 'Night Guard', 'role' => 0, 'on_device' => true]);
        $this->travelTo('2026-12-10 15:00:00');
    }

    private function punch(string ...$times): void
    {
        DB::table('attendance_logs')->insert(array_map(fn ($t) => [
            'user_id' => '7701', 'punch_state' => 'CHECK IN', 'punch_time' => $t, 'source' => 'device',
        ], $times));
    }

    /** @return array<string, array<string, mixed>> d/m/Y => row */
    private function rows(): array
    {
        $report = app(MonthlyReportBuilder::class)->build('2026-12', '7701', '09:30', '17:00');

        return array_column($report['employees'][0]['rows'], null, 'date');
    }

    public function test_by_default_days_run_midnight_to_midnight(): void
    {
        $this->punch('2026-12-01 20:00:00', '2026-12-02 02:00:00');

        $rows = $this->rows();
        $this->assertSame(['20:00', '00:00'], [$rows['01/12/2026']['in'], $rows['01/12/2026']['out']]);
        $this->assertSame('02:00', $rows['02/12/2026']['in']);
    }

    public function test_a_shift_past_midnight_stays_on_one_row(): void
    {
        WorkDay::save('04:00');
        // Tue night shift 20:00 → 02:00 Wed, then a normal Wed day shift
        $this->punch('2026-12-01 20:00:00', '2026-12-02 02:00:00', '2026-12-02 08:55:00', '2026-12-02 17:10:00');

        $rows = $this->rows();
        $this->assertSame(['Pr', '20:00', '02:00'], [$rows['01/12/2026']['pr_ab'], $rows['01/12/2026']['in'], $rows['01/12/2026']['out']]);
        // Leaving at 02:00 the next morning is not "early out before 17:00"; only the 20:00 arrival is late
        $this->assertSame(630, $rows['01/12/2026']['late_minutes']);
        $this->assertSame(['08:55', '17:10', '00:00'], [$rows['02/12/2026']['in'], $rows['02/12/2026']['out'], $rows['02/12/2026']['in_2']]);
        $this->assertSame(0, $rows['02/12/2026']['late_minutes']);

        $day = app(MonthlyReportBuilder::class)->summarizeUserDay('7701', null, '2026-12-01');
        $this->assertSame(['20:00', '02:00'], [$day['in'], $day['out']]);
    }

    public function test_today_is_not_over_until_the_day_start(): void
    {
        WorkDay::save('04:00');
        $this->travelTo('2026-12-11 02:00:00');

        $rows = $this->rows();
        $this->assertSame('Ab', $rows['10/12/2026']['pr_ab']);   // today's working day, still running
        $this->assertSame('-', $rows['11/12/2026']['pr_ab']);    // starts at 04:00
    }

    public function test_the_terminal_labels_the_first_punch_of_the_working_day_as_check_in(): void
    {
        WorkDay::save('04:00');
        app(AttendanceStore::class)->savePushedPunches([
            ['7701', '2026-12-01 20:00:00', 255, 1],
            ['7701', '2026-12-02 02:00:00', 255, 1],
        ]);

        $states = DB::table('attendance_logs')->orderBy('punch_time')->pluck('punch_state')->all();
        $this->assertSame(['CHECK IN', 'CHECK OUT'], $states);
    }

    public function test_editing_a_night_shift_saves_the_out_on_the_next_date(): void
    {
        WorkDay::save('04:00');
        $this->punch('2026-12-01 20:05:00');

        $this->actingAs($this->admin)->from('/reports')->put('/attendance/day', [
            'user_id' => '7701', 'date' => '2026-12-01', 'in' => '20:05', 'out' => '02:15', 'reason' => 'Forgot to punch out',
        ])->assertSessionHasNoErrors();

        $this->assertSame(['2026-12-01 20:05:00', '2026-12-02 02:15:00'],
            DB::table('attendance_logs')->orderBy('punch_time')->pluck('punch_time')->map(fn ($t) => (string) $t)->all());

        $this->actingAs($this->admin)->getJson('/attendance/day?user_id=7701&date=2026-12-01')
            ->assertJsonPath('fields.in', '20:05')->assertJsonPath('fields.out', '02:15');

        // Out must still come after In within the working day
        $this->actingAs($this->admin)->put('/attendance/day', [
            'user_id' => '7701', 'date' => '2026-12-01', 'in' => '02:15', 'out' => '20:05', 'reason' => 'x',
        ])->assertSessionHasErrors('out');
    }

    public function test_admins_set_the_day_start_and_it_is_logged(): void
    {
        $this->actingAs($this->admin)->get('/settings')->assertOk()->assertSee('Day starts at');

        $this->actingAs($this->admin)->post('/settings/day-start', ['day_starts_at' => '04:00'])->assertSessionHasNoErrors();
        $this->assertSame('04:00', WorkDay::start());
        $this->assertDatabaseHas('activity_logs', ['action' => 'settings.day_start']);
        $this->actingAs($this->admin)->get('/reports?month=2026-12')->assertSee('Each day runs from 04:00');

        $this->actingAs($this->admin)->post('/settings/day-start', ['day_starts_at' => '15:00'])->assertSessionHasErrors('day_starts_at', null, 'workday');
        $this->assertSame('04:00', WorkDay::start());

        $viewer = User::factory()->create(['role' => 'viewer']);
        $this->actingAs($viewer)->post('/settings/day-start', ['day_starts_at' => '00:00'])->assertForbidden();
    }
}
