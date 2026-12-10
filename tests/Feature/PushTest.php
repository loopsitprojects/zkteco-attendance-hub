<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AttendanceStore;
use App\Services\DeviceSync;
use App\Services\Terminal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The terminal pushing punches to this server (Cloud Server / ADMS). */
class PushTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(Terminal::class)->saveSettings(['ip' => '192.168.1.5', 'port' => 4370, 'mode' => 'push', 'push_serials' => 'TESTSN1']);
    }

    private function push(string $table, string $body, string $sn = 'TESTSN1')
    {
        return $this->call('POST', "/iclock/cdata?SN={$sn}&table={$table}&Stamp=1", [], [], [], ['CONTENT_TYPE' => 'text/plain'], $body);
    }

    public function test_unknown_terminals_are_refused(): void
    {
        $this->get('/iclock/cdata?SN=INTRUDER&options=all')->assertForbidden();
        $this->push('ATTLOG', "1\t2026-11-16 08:00:00\t0\t1", 'INTRUDER')->assertForbidden();
        $this->assertSame(0, DB::table('attendance_logs')->count());
    }

    public function test_handshake_tells_the_terminal_to_send_everything_in_real_time(): void
    {
        $this->get('/iclock/cdata?SN=TESTSN1&options=all&pushver=2.4.1')
            ->assertOk()
            ->assertSee('GET OPTION FROM: TESTSN1')
            ->assertSee('ATTLOGStamp=None')
            ->assertSee('Realtime=1');
    }

    public function test_users_and_punches_are_saved_with_check_in_and_out(): void
    {
        $this->push('OPERLOG', "USER PIN=5501\tName=Sakina\tPri=0\tPasswd=\tCard=[0000000000]\tGrp=1\tTZ=0\nOPLOG 4\t0\t2026-11-16 07:00:00\t0\t0\t0\t0")
            ->assertOk()->assertSee('OK');
        $this->assertSame('Sakina', DB::table('employees')->where('user_id', '5501')->value('name'));

        // Sent out of order, plus a duplicate and a broken line
        $this->push('ATTLOG', "5501\t2026-11-16 17:05:00\t0\t1\t0\t0\n5501\t2026-11-16 08:01:00\t0\t1\t0\t0\n5501\t2026-11-16 08:01:00\t0\t1\t0\t0\ngarbage")
            ->assertOk()->assertSee('OK: 3');

        $rows = DB::table('attendance_logs')->orderBy('punch_time')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['CHECK IN', 'CHECK OUT'], $rows->pluck('punch_state')->all());
        $this->assertSame('Sakina', $rows[0]->employee_name);
        $this->assertSame('Fingerprint', $rows[0]->verify_type);
        $this->assertSame('push', $rows[0]->source);

        // A late earlier punch becomes the Check In; the old first one becomes a Check Out
        $this->push('ATTLOG', "5501\t2026-11-16 07:45:00\t0\t1\t0\t0")->assertOk();
        $states = DB::table('attendance_logs')->orderBy('punch_time')->pluck('punch_state')->all();
        $this->assertSame(['CHECK IN', 'CHECK OUT', 'CHECK OUT'], $states);
    }

    public function test_people_go_to_https_but_the_terminal_stays_on_http(): void
    {
        config(['app.url' => 'https://attendance.example.com']);

        $this->get('http://attendance.example.com/login')->assertRedirect('https://attendance.example.com/login');
        $this->get('http://attendance.example.com/iclock/cdata?SN=TESTSN1&options=all')->assertOk();
    }

    public function test_check_ins_mark_the_terminal_online(): void
    {
        $this->get('/iclock/getrequest?SN=TESTSN1&INFO=Ver%206.60,53,106,29185,192.168.1.77')->assertOk()->assertSee('OK');

        $state = DB::table('device_state')->pluck('value', 'key');
        $this->assertSame('192.168.1.77', $state['push_ip']);
        $this->assertSame(29185, json_decode($state['sizes'], true)['records']);
        $this->assertTrue(app(DeviceSync::class)->status()['connected']);
    }

    public function test_sync_asks_the_terminal_to_send_everything_again(): void
    {
        $this->push('ATTLOG', "1\t2026-11-16 08:00:00\t0\t1")->assertOk();
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post('/device/sync')->assertRedirect()->assertSessionHas('success');

        // Next check-in: the terminal gets the "send all punches" command
        $cmd = $this->get('/iclock/getrequest?SN=TESTSN1')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/^C:(\d+):DATA QUERY ATTLOG StartTime=2000-01-01 00:00:00\tEndTime=2099-12-31 23:59:59$/', $cmd);
        $id = explode(':', $cmd)[1];
        $this->assertSame('OK', $this->get('/iclock/getrequest?SN=TESTSN1')->getContent(), 'sent only once');

        // It accepts and re-sends: old punches are skipped, missing ones are added
        $this->call('POST', '/iclock/devicecmd?SN=TESTSN1', [], [], [], ['CONTENT_TYPE' => 'text/plain'], "ID={$id}&Return=0&CMD=DATA")->assertOk();
        $this->push('ATTLOG', "1\t2026-11-16 08:00:00\t0\t1\n1\t2026-11-16 17:05:00\t1\t1\n2\t2026-11-17 08:10:00\t0\t1")->assertOk();

        $this->assertSame(3, DB::table('attendance_logs')->count());
        $this->assertSame('', app(AttendanceStore::class)->deviceState()['resend_step']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'device.resend']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'terminal.resend']);
    }

    public function test_older_firmware_falls_back_to_a_full_upload_on_its_next_handshake(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post('/device/sync');

        $id = explode(':', $this->get('/iclock/getrequest?SN=TESTSN1')->getContent())[1];
        $this->call('POST', '/iclock/devicecmd?SN=TESTSN1', [], [], [], ['CONTENT_TYPE' => 'text/plain'], "ID={$id}&Return=-1002&CMD=DATA")->assertOk();

        $this->assertMatchesRegularExpression('/^C:\d+:CHECK$/', $this->get('/iclock/getrequest?SN=TESTSN1')->getContent());
        $this->get('/iclock/cdata?SN=TESTSN1&options=all')->assertSee('ATTLOGStamp=0');
        // Only once: a later restart of the terminal doesn't upload everything again
        $this->get('/iclock/cdata?SN=TESTSN1&options=all')->assertSee('ATTLOGStamp=None');
    }

    public function test_a_damaged_line_does_not_block_the_rest_of_the_upload(): void
    {
        $body = implode("\n", [
            "1\t2026-11-16 08:00:00\t0\t1",
            "1\t2026-02-30 08:00:00\t0\t1",                       // no such date
            str_repeat('9', 30)."\t2026-11-16 08:00:00\t0\t1",    // ID too long for the column
            "2\t2026-11-16 25:00:00\t0\t1",                       // no such hour
            "2\t2026-11-16 08:30:00\t0\t1",
        ]);

        $this->push('ATTLOG', $body)->assertOk()->assertSee('OK: 2');
        $this->assertSame(2, DB::table('attendance_logs')->count());
    }
}
