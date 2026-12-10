<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\MonthlyReportBuilder;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use ZipArchive;

class MonthlyReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_open_reports(): void
    {
        $this->get('/reports')->assertRedirect('/login');
        $this->get('/reports/export')->assertRedirect('/login');
    }

    public function test_monthly_report_matches_screenshot_rules_and_excludes_removed_fields(): void
    {
        $viewer = User::factory()->create(['role' => 'viewer']);

        DB::table('employees')->insert([
            ['user_id' => '000207', 'name' => 'Kavindi Witharana', 'role' => 0, 'on_device' => true],
            ['user_id' => '000208', 'name' => 'Micaiah Fernando', 'role' => 0, 'on_device' => true],
        ]);

        // Replicate key dates from October 2026 in the reference sheet
        $punches = [
            // 01/10/2026 (Thu): In 09:30, Out 16:53 => Late 00:07
            ['user_id' => '000207', 'punch_state' => 'CHECK IN', 'punch_time' => '2026-10-01 09:30:00'],
            ['user_id' => '000207', 'punch_state' => 'CHECK OUT', 'punch_time' => '2026-10-01 16:53:00'],
            // 02/10/2026 (Fri): In 09:07, Out 17:17 => Late 00:00
            ['user_id' => '000207', 'punch_state' => 'CHECK IN', 'punch_time' => '2026-10-02 09:07:00'],
            ['user_id' => '000207', 'punch_state' => 'CHECK OUT', 'punch_time' => '2026-10-02 17:17:00'],
            // 03/10/2026 (Sat): Punched In 08:30, Out 17:00 => Saturday Pr, Late 00:00
            ['user_id' => '000207', 'punch_state' => 'CHECK IN', 'punch_time' => '2026-10-03 08:30:00'],
            ['user_id' => '000207', 'punch_state' => 'CHECK OUT', 'punch_time' => '2026-10-03 17:00:00'],
            // 08/10/2026 (Thu): In 09:50, Out 18:51 => Late 00:20
            ['user_id' => '000207', 'punch_state' => 'CHECK IN', 'punch_time' => '2026-10-08 09:50:00'],
            ['user_id' => '000207', 'punch_state' => 'CHECK OUT', 'punch_time' => '2026-10-08 18:51:00'],
            // 09/10/2026 (Fri): In 09:18, Out 16:24 => Late 00:36
            ['user_id' => '000207', 'punch_state' => 'CHECK IN', 'punch_time' => '2026-10-09 09:18:00'],
            ['user_id' => '000207', 'punch_state' => 'CHECK OUT', 'punch_time' => '2026-10-09 16:24:00'],
            // 13/10/2026 (Tue): 4 punches with In 09:46, Out 12:30, In 2 13:15, Out 2 17:20 => Late 00:16
            ['user_id' => '000207', 'punch_state' => 'CHECK IN', 'punch_time' => '2026-10-13 09:46:00'],
            ['user_id' => '000207', 'punch_state' => 'CHECK OUT', 'punch_time' => '2026-10-13 12:30:00'],
            ['user_id' => '000207', 'punch_state' => 'CHECK IN', 'punch_time' => '2026-10-13 13:15:00'],
            ['user_id' => '000207', 'punch_state' => 'CHECK OUT', 'punch_time' => '2026-10-13 17:20:00'],
        ];
        DB::table('attendance_logs')->insert($punches);

        $report = app(MonthlyReportBuilder::class)->build('2026-10', '000207');
        $this->assertSame('01/10/2026 - 31/10/2026', $report['period_label']);
        $this->assertCount(1, $report['employees']);

        $emp = $report['employees'][0];
        $this->assertCount(31, $emp['rows']);

        // Day 1 (01/10/2026)
        $this->assertSame('01/10/2026', $emp['rows'][0]['date']);
        $this->assertSame('Working Day', $emp['rows'][0]['day']);
        $this->assertSame('Pr', $emp['rows'][0]['pr_ab']);
        $this->assertSame('09:30', $emp['rows'][0]['in']);
        $this->assertSame('16:53', $emp['rows'][0]['out']);
        $this->assertSame('00:07', $emp['rows'][0]['late']);

        // Day 3 (03/10/2026 Saturday with punch)
        $this->assertSame('Saturday', $emp['rows'][2]['day']);
        $this->assertSame('Pr', $emp['rows'][2]['pr_ab']);
        $this->assertSame('00:00', $emp['rows'][2]['late']);

        // Day 4 (04/10/2026 Sunday without punch)
        $this->assertSame('Sunday', $emp['rows'][3]['day']);
        $this->assertSame('-', $emp['rows'][3]['pr_ab']);
        $this->assertSame('00:00', $emp['rows'][3]['in']);

        // Day 5 (05/10/2026 Monday without punch)
        $this->assertSame('Working Day', $emp['rows'][4]['day']);
        $this->assertSame('Ab', $emp['rows'][4]['pr_ab']);

        // Day 8 (08/10/2026)
        $this->assertSame('00:20', $emp['rows'][7]['late']);

        // Day 9 (09/10/2026)
        $this->assertSame('00:36', $emp['rows'][8]['late']);

        // Day 13 (4 punches)
        $this->assertSame('09:46', $emp['rows'][12]['in']);
        $this->assertSame('12:30', $emp['rows'][12]['out']);
        $this->assertSame('13:15', $emp['rows'][12]['in_2']);
        $this->assertSame('17:20', $emp['rows'][12]['out_2']);
        $this->assertSame('00:16', $emp['rows'][12]['late']);

        // Page view renders cleanly without excluded fields
        $res = $this->actingAs($viewer)->get('/reports?month=2026-10&user_id=000207');
        $res->assertOk();
        $res->assertSee('Summarized Attendance Report For the period 01/10/2026 - 31/10/2026');
        $res->assertSee('000207');
        $res->assertSee('Kavindi Witharana');
        $res->assertDontSee('Designation');
        $res->assertDontSee('Level 1');
        $res->assertDontSee('Leave Type');
        $res->assertDontSee('Leave Amount');
        $res->assertDontSee('<th>Shift</th>', false);
        $res->assertDontSee('sheet-tabs');

        // Default pagination shows 1 employee per page and moves to page 2 cleanly
        $page1 = $this->actingAs($viewer)->get('/reports?month=2026-10');
        $page1->assertOk();
        $page1->assertSee('Kavindi Witharana');
        $page1->assertDontSee('id="sheet-000208"', false);
        $page1->assertSee('Showing 1 of 2 employees');
        $page1->assertDontSee('sheet-tabs');

        $page2 = $this->actingAs($viewer)->get('/reports?month=2026-10&page=2');
        $page2->assertOk();
        $page2->assertSee('Micaiah Fernando');
        $page2->assertDontSee('id="sheet-000207"', false);
        $page2->assertSee('Showing 2 of 2 employees');

        // Selecting a larger page size renders multiple employees together
        $allRes = $this->actingAs($viewer)->get('/reports?month=2026-10&per_page=5');
        $allRes->assertOk();
        $allRes->assertSee('id="sheet-000207"', false);
        $allRes->assertSee('id="sheet-000208"', false);

        // Clearing early_out_before counts arrival lateness only
        $arrivalOnly = app(MonthlyReportBuilder::class)->build('2026-10', '000207', '09:30', '');
        $this->assertSame('00:00', $arrivalOnly['employees'][0]['rows'][0]['late']);
        $this->assertSame('00:00', $arrivalOnly['employees'][0]['rows'][8]['late']);
        $this->assertSame('00:20', $arrivalOnly['employees'][0]['rows'][7]['late']);
    }

    public function test_excel_export_builds_valid_multi_sheet_xlsx_workbook(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        DB::table('employees')->insert([
            ['user_id' => '000207', 'name' => 'Kavindi Witharana', 'role' => 0, 'on_device' => true],
            ['user_id' => '000208', 'name' => 'Kavindi Witharana', 'role' => 0, 'on_device' => true],
            ['user_id' => '000209', 'name' => 'Micaiah: Test/Name*1', 'role' => 0, 'on_device' => true],
        ]);
        DB::table('attendance_logs')->insert([
            ['user_id' => '000207', 'punch_state' => 'CHECK IN', 'punch_time' => '2026-10-08 09:50:00'],
        ]);

        $response = $this->actingAs($admin)->get('/reports/export?month=2026-10&filtered=1&late_after=09:30&early_out_before=17:00');
        $response->assertOk();
        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            (string) $response->headers->get('Content-Type')
        );

        $file = $response->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file) === true);

        $workbookXml = $zip->getFromName('xl/workbook.xml');
        $this->assertIsString($workbookXml);
        $this->assertStringContainsString('Kavindi Witharana', $workbookXml);
        $this->assertStringContainsString('Kavindi Witharana (000208)', $workbookXml);
        $this->assertStringNotContainsString('Micaiah:', $workbookXml);

        $sheet1 = $zip->getFromName('xl/worksheets/sheet1.xml');
        $this->assertIsString($sheet1);
        $this->assertStringContainsString('Summarized Attendance Report For the period 01/10/2026 - 31/10/2026', $sheet1);
        $this->assertStringContainsString('000207', $sheet1);
        $this->assertStringContainsString('09:50', $sheet1);
        $this->assertStringContainsString('00:20', $sheet1);
        $this->assertStringNotContainsString('Leave Type', $sheet1);
        $this->assertStringNotContainsString('Designation', $sheet1);

        $zip->close();
    }

    public function test_custom_date_range_filtering_and_csv_download(): void
    {
        $viewer = User::factory()->create(['role' => 'viewer']);

        DB::table('employees')->insert([
            ['user_id' => '000207', 'name' => 'Kavindi Witharana', 'role' => 0, 'on_device' => true],
        ]);
        DB::table('attendance_logs')->insert([
            ['user_id' => '000207', 'punch_state' => 'CHECK IN', 'punch_time' => '2026-10-01 09:30:00'],
            ['user_id' => '000207', 'punch_state' => 'CHECK OUT', 'punch_time' => '2026-10-01 16:53:00'],
            ['user_id' => '000207', 'punch_state' => 'CHECK IN', 'punch_time' => '2026-11-02 09:05:00'],
            ['user_id' => '000207', 'punch_state' => 'CHECK OUT', 'punch_time' => '2026-11-02 17:10:00'],
        ]);

        // Cross-month custom range (2026-10-30 to 2026-11-02 = 4 days)
        $res = $this->actingAs($viewer)->get('/reports?from_date=2026-10-30&to_date=2026-11-02&user_id=000207');
        $res->assertOk();
        $res->assertSee('Summarized Attendance Report For the period 30/10/2026 - 02/11/2026');
        $res->assertSee('02/11/2026');
        $res->assertSee('09:05');
        $res->assertDontSee('01/10/2026');

        // CSV export for 2026-10-01 to 2026-10-04 (Thu Pr, Fri Ab, Sat -, Sun -)
        $csvRes = $this->actingAs($viewer)->get('/reports/export?format=csv&from_date=2026-10-01&to_date=2026-10-04&user_id=000207');
        $csvRes->assertOk();
        $this->assertStringContainsString('text/csv', (string) $csvRes->headers->get('Content-Type'));
        $this->assertStringContainsString('summarized_attendance_2026-10-01_to_2026-10-04_Kavindi_Witharana.csv', (string) $csvRes->headers->get('Content-Disposition'));

        $csvContent = $csvRes->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csvContent);
        $lines = array_values(array_filter(explode("\n", trim(substr($csvContent, 3)))));
        $this->assertCount(5, $lines); // header + 4 days

        $header = str_getcsv($lines[0]);
        $this->assertSame(['Number', 'Name', 'Date', 'Day', 'Pr/Ab', 'In', 'Out', 'In 2', 'Out 2', 'Late'], $header);

        $day1 = str_getcsv($lines[1]);
        $this->assertSame(['000207', 'Kavindi Witharana', '01/10/2026', 'Working Day', 'Pr', '09:30', '16:53', '00:00', '00:00', '00:07'], $day1);

        $day4 = str_getcsv($lines[4]);
        $this->assertSame(['000207', 'Kavindi Witharana', '04/10/2026', 'Sunday', '-', '00:00', '00:00', '00:00', '00:00', '00:00'], $day4);
    }

    public function test_days_still_to_come_show_a_dash_not_absent(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 15:00:00'));
        DB::table('employees')->insert(['user_id' => '000207', 'name' => 'Kavindi Witharana', 'role' => 0, 'on_device' => true]);
        DB::table('attendance_logs')->insert(['user_id' => '000207', 'punch_state' => 'CHECK IN', 'punch_time' => '2026-12-09 09:00:00']);

        $emp = app(MonthlyReportBuilder::class)->build('2026-12', '000207')['employees'][0];
        $byDate = collect($emp['rows'])->keyBy('iso_date');

        $this->assertSame('Pr', $byDate['2026-12-09']['pr_ab']);
        $this->assertSame('Ab', $byDate['2026-12-10']['pr_ab'], 'today without a punch is still absent');
        $this->assertSame('-', $byDate['2026-12-11']['pr_ab']);   // Friday, not yet
        $this->assertSame('-', $byDate['2026-12-31']['pr_ab']);
        // 1–10 Dec: 8 working days, 1 present, so 7 absent; the 21 days to come count as neither
        $this->assertSame(1, $emp['present_days']);
        $this->assertSame(7, $emp['absent_days']);
        $this->assertSame(2, $emp['off_days']);
    }
}
