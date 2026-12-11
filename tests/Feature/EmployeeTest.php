<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AttendanceStore;
use App\Services\MonthlyReportBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Naming employees on the website, including people who only appear in punches. */
class EmployeeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('employees')->insert(['user_id' => '205', 'device_uid' => 7, 'name' => 'Sahanh', 'role' => 0, 'on_device' => true]);
        DB::table('attendance_logs')->insert([
            ['user_id' => '205', 'employee_name' => 'Sahanh', 'punch_state' => 'CHECK IN', 'punch_time' => '2026-11-02 09:00:00'],
            ['user_id' => '234', 'employee_name' => null, 'punch_state' => 'CHECK IN', 'punch_time' => '2026-11-02 09:10:00'],
            ['user_id' => '234', 'employee_name' => null, 'punch_state' => 'CHECK OUT', 'punch_time' => '2026-11-02 17:00:00'],
        ]);
    }

    public function test_people_with_punches_but_no_record_are_listed(): void
    {
        $viewer = User::factory()->create(['role' => 'viewer']);

        $this->actingAs($viewer)->get('/employees')
            ->assertOk()
            ->assertSee('"user_id":"234"', false)
            ->assertSee('Not on terminal')
            ->assertDontSee('onclick="openEmployee()"', false)   // viewers can't add or edit
            ->assertSee('const canEditEmployees = false', false);
    }

    public function test_an_admin_names_someone_and_reports_use_it(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post('/employees', ['user_id' => '234', 'name' => '  Nimal   Perera ', 'original_user_id' => '234'])
            ->assertRedirect()->assertSessionHas('success');

        $this->assertDatabaseHas('employees', ['user_id' => '234', 'name' => 'Nimal Perera', 'name_locked' => 1, 'on_device' => 0]);
        $this->assertSame(2, DB::table('attendance_logs')->where('employee_name', 'Nimal Perera')->count());
        $this->assertSame('Nimal Perera', app(MonthlyReportBuilder::class)->employeeOptions()['234']);
        $this->assertDatabaseHas('activity_logs', ['category' => 'employees', 'action' => 'employee.renamed']);
    }

    public function test_a_name_set_here_survives_the_terminal_reporting_its_own(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post('/employees', ['user_id' => '205', 'name' => 'Sahan Jayasuriya', 'original_user_id' => '205']);

        // Push update and a full sync from the terminal both still say "Sahanh"
        app(AttendanceStore::class)->saveEmployee('205', 'Sahanh', 0, '0', '');
        app(AttendanceStore::class)->saveEmployees([7 => ['205', 'Sahanh', '0', '', 0, '', '']]);

        $this->assertDatabaseHas('employees', ['user_id' => '205', 'name' => 'Sahan Jayasuriya', 'on_device' => 1]);
    }

    public function test_adding_a_new_employee_and_refusing_duplicates(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post('/employees', ['user_id' => '300', 'name' => 'New Starter'])->assertSessionHas('success');
        $this->assertDatabaseHas('employees', ['user_id' => '300', 'name' => 'New Starter', 'on_device' => 0]);

        $this->actingAs($admin)->post('/employees', ['user_id' => '205', 'name' => 'Someone Else'])
            ->assertSessionHasErrors(['user_id'], null, 'employee');
        $this->actingAs($admin)->post('/employees', ['user_id' => 'bad id!', 'name' => 'X'])
            ->assertSessionHasErrors(['user_id'], null, 'employee');
        $this->assertDatabaseHas('employees', ['user_id' => '205', 'name' => 'Sahanh']);
    }

    public function test_viewers_cannot_rename(): void
    {
        $viewer = User::factory()->create(['role' => 'viewer']);

        $this->actingAs($viewer)->post('/employees', ['user_id' => '234', 'name' => 'X'])->assertForbidden();
        $this->assertDatabaseMissing('employees', ['user_id' => '234']);
    }
}
