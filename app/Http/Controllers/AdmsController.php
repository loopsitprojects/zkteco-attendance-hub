<?php

namespace App\Http\Controllers;

use App\Services\ActivityLog;
use App\Services\AttendanceStore;
use App\Services\Terminal;
use App\Services\WebhookDispatcher;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Receives punches pushed by the terminal (ZKTeco "Cloud Server" / ADMS / iclock protocol).
 * The terminal connects out to this server, so no port forwarding is needed at the office.
 * Only terminals whose serial number is listed in the Connection settings are accepted.
 */
class AdmsController extends Controller
{
    public function __construct(
        private Terminal $terminal,
        private AttendanceStore $store,
        private WebhookDispatcher $webhooks,
    ) {}

    /** Handshake: the terminal asks how to upload. */
    public function handshake(Request $request)
    {
        $sn = $this->authorise($request);
        $this->seen($sn, $request);

        // Older firmware re-sends everything when told the server has nothing (stamp 0)
        $stamp = 'None';
        if (($this->store->deviceState()['resend_step'] ?? '') === 'stamp0') {
            $stamp = '0';
            $this->store->saveDeviceState(['resend_step' => '']);
            ActivityLog::record('device', 'terminal.resend',
                "Terminal {$sn} is sending all its punches again. Punches already saved are skipped.",
                ['serial' => $sn, 'method' => 'stamp'], user: false);
        }

        return $this->text(implode("\n", [
            "GET OPTION FROM: {$sn}",
            "ATTLOGStamp={$stamp}",    // None: upload every punch not yet sent; 0: upload all
            'OPERLOGStamp=9999',
            'ATTPHOTOStamp=None',
            'ErrorDelay=30',
            'Delay=10',                // check in every 10 seconds
            'TransTimes=00:00;14:05',
            'TransInterval=1',
            'TransFlag=TransData AttLog OpLog EnrollUser ChgUser',
            'Realtime=1',              // send each punch the moment it happens
            'Encrypt=None',
        ]));
    }

    /** Data upload: punches (ATTLOG) and user details (OPERLOG / USERINFO). */
    public function upload(Request $request)
    {
        $sn = $this->authorise($request);
        $this->seen($sn, $request);
        $lines = preg_split('/\r\n|\n|\r/', trim((string) $request->getContent())) ?: [];
        $table = strtoupper((string) $request->query('table'));

        if ($table === 'ATTLOG') {
            $punches = [];
            foreach ($lines as $line) {
                $f = explode("\t", $line);
                $userId = trim($f[0] ?? '');
                $time = trim($f[1] ?? '');
                // Skip damaged lines instead of failing the batch: a failed batch is re-sent forever
                if ($userId === '' || strlen($userId) > 24
                    || ! preg_match('/^(\d{4})-(\d{2})-(\d{2}) ([01]\d|2[0-3]):[0-5]\d:[0-5]\d$/', $time, $m)
                    || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                    if ($userId !== '' || $time !== '') {
                        Log::warning('Skipped a damaged punch line from the terminal', ['sn' => $sn, 'line' => mb_substr($line, 0, 200)]);
                    }

                    continue;
                }
                $punches[] = [$userId, $time, (int) ($f[2] ?? 255), (int) ($f[3] ?? 1)];
            }
            $inserted = [];
            $saved = $this->store->savePushedPunches($punches, $inserted);
            if ($inserted !== []) {
                $this->webhooks->dispatchAfterResponse(
                    'punch.received',
                    array_map(fn ($r) => $r + ['device_serial' => $sn], $inserted)
                );
            }

            return $this->text("OK: {$saved}");
        }

        if (in_array($table, ['OPERLOG', 'USERINFO'], true)) {
            $count = 0;
            $changed = [];
            foreach ($lines as $line) {
                // "USER PIN=5501<TAB>Name=Sakina<TAB>Pri=0<TAB>Card=..." (USERINFO has no "USER " prefix)
                if ($table === 'OPERLOG' && ! str_starts_with($line, 'USER ')) {
                    continue;
                }
                $user = $this->fields(preg_replace('/^USER /', '', $line));
                if (($user['PIN'] ?? '') === '') {
                    continue;
                }
                $card = trim($user['Card'] ?? '', '[] ');
                $emp = $this->store->saveEmployee(
                    $user['PIN'],
                    $user['Name'] ?? null,
                    (int) ($user['Pri'] ?? 0),
                    $card === '' || trim($card, '0') === '' ? '0' : $card,
                    $user['Grp'] ?? null,
                );
                if ($emp !== null) {
                    $changed[] = $emp + ['device_serial' => $sn];
                }
                $count++;
            }
            if ($changed !== []) {
                $this->webhooks->dispatchAfterResponse('employee.updated', $changed);
                $names = array_map(fn ($e) => ($e['employee_name'] ?: 'No name')." (#{$e['user_id']})", $changed);
                ActivityLog::record('device', 'terminal.employees',
                    sprintf('Terminal %s reported %d new or changed employee(s): %s', $sn, count($changed), implode(', ', array_slice($names, 0, 10)).(count($names) > 10 ? '…' : '')),
                    ['employees' => $names], user: false);
            }

            return $this->text('OK: '.max($count, count($lines)));
        }

        // Fingerprint templates, photos and other tables are acknowledged but not stored.
        return $this->text('OK: '.count($lines));
    }

    /** The terminal checks in every few seconds and asks for commands. */
    public function poll(Request $request)
    {
        $sn = $this->authorise($request);
        $this->seen($sn, $request);

        // "Send all punches again", requested from Sync from device in push mode
        $state = $this->store->deviceState();
        $step = $state['resend_step'] ?? '';
        if ($step === 'query_sent' && time() - (int) ($state['resend_at'] ?? 0) > 120) {
            $step = 'check';   // no answer to DATA QUERY: firmware too old for it
        }
        if ($step === 'query') {
            $id = (string) time();
            $this->store->saveDeviceState(['resend_step' => 'query_sent', 'resend_cmd' => $id, 'resend_at' => time()]);

            return $this->text("C:{$id}:DATA QUERY ATTLOG StartTime=2000-01-01 00:00:00\tEndTime=2099-12-31 23:59:59");
        }
        if ($step === 'check') {
            $id = (string) time();
            // CHECK makes the terminal ask for its settings again; the handshake then says stamp 0
            $this->store->saveDeviceState(['resend_step' => 'stamp0', 'resend_cmd' => $id, 'resend_at' => time()]);

            return $this->text("C:{$id}:CHECK");
        }

        return $this->text('OK');
    }

    /** Results of commands the terminal ran: "ID=…&Return=…&CMD=…", one per line. */
    public function commandResult(Request $request)
    {
        $sn = $this->authorise($request);
        $this->seen($sn, $request);

        $state = $this->store->deviceState();
        foreach (preg_split('/\r\n|\n|\r/', trim((string) $request->getContent())) ?: [] as $line) {
            parse_str($line, $r);
            if (($state['resend_step'] ?? '') !== 'query_sent' || (string) ($r['ID'] ?? '') !== ($state['resend_cmd'] ?? '')) {
                continue;
            }
            if ((int) ($r['Return'] ?? -1) >= 0) {
                $this->store->saveDeviceState(['resend_step' => '']);
                ActivityLog::record('device', 'terminal.resend',
                    "Terminal {$sn} is sending all its punches again. Punches already saved are skipped.",
                    ['serial' => $sn, 'method' => 'query'], user: false);
            } else {
                // Firmware without DATA QUERY: fall back to CHECK + stamp 0 at the next check-in
                $this->store->saveDeviceState(['resend_step' => 'check']);
            }
        }

        return $this->text('OK');
    }

    private function authorise(Request $request): string
    {
        $sn = trim((string) $request->query('SN'));
        if ($sn === '' || ! in_array($sn, $this->terminal->pushSerials(), true)) {
            Log::warning('Push from an unknown terminal was refused', ['sn' => $sn, 'ip' => $request->ip()]);
            // A refused terminal retries every few seconds: record it once an hour
            if (Cache::add('adms-refused:'.sha1($sn.'|'.$request->ip()), 1, 3600)) {
                ActivityLog::record('device', 'terminal.refused',
                    'Refused a terminal that is not on the allowed list (serial '.($sn !== '' ? $sn : 'missing').')',
                    ['serial' => $sn, 'ip' => $request->ip()], user: false);
            }
            abort(response('Unknown device', 403, ['Content-Type' => 'text/plain']));
        }

        return $sn;
    }

    /** Records that the terminal is online, plus what it reports about itself. */
    private function seen(string $sn, Request $request): void
    {
        // Saving on every 10-second check-in is wasteful; once a minute is plenty.
        if (! Cache::add("adms-seen:{$sn}", 1, 60) && ! $request->has('INFO')) {
            return;
        }
        $lastSeen = (int) ($this->store->deviceState()['push_last_seen'] ?? 0);
        if (time() - $lastSeen > 600) {
            ActivityLog::record('device', 'terminal.online',
                $lastSeen ? "Terminal {$sn} is back online after ".now()->subSeconds(time() - $lastSeen)->diffForHumans(syntax: CarbonInterface::DIFF_ABSOLUTE).' without contact' : "Terminal {$sn} connected for the first time",
                ['serial' => $sn, 'last_contact' => $lastSeen ? date('Y-m-d H:i:s', $lastSeen) : null], user: false);
        }
        $values = ['push_last_seen' => time(), 'serialNumber' => $sn];

        // INFO=firmware,users,fingerprints,punches,ip,...
        if ($info = $request->query('INFO')) {
            $p = explode(',', (string) $info);
            if (isset($p[0]) && $p[0] !== '') {
                $values['version'] = $p[0];
            }
            if (isset($p[4]) && filter_var($p[4], FILTER_VALIDATE_IP)) {
                $values['push_ip'] = $p[4];
            }
            $sizes = json_decode($this->store->deviceState()['sizes'] ?? '{}', true) ?: [];
            foreach (['users' => 1, 'fingers' => 2, 'records' => 3] as $key => $i) {
                if (isset($p[$i]) && is_numeric($p[$i])) {
                    $sizes[$key] = (int) $p[$i];
                }
            }
            $values['sizes'] = json_encode($sizes);
            $values['sizes_at'] = now()->format('Y-m-d H:i:s');
        }
        $values['last_seen'] = now()->format('Y-m-d H:i:s');
        $this->store->saveDeviceState($values);
    }

    private function fields(string $line): array
    {
        $out = [];
        foreach (explode("\t", $line) as $pair) {
            [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
            $out[trim($k)] = trim($v);
        }

        return $out;
    }

    private function text(string $body)
    {
        return response($body, 200, ['Content-Type' => 'text/plain']);
    }
}
