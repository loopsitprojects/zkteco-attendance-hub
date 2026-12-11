<?php

namespace App\Http\Controllers;

use App\Services\ActivityLog;
use App\Services\AttendanceStore;
use App\Services\Terminal;
use App\Services\WorkDay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

class SettingsController extends Controller
{
    public function edit(Terminal $terminal, AttendanceStore $store)
    {
        $state = $store->deviceState();
        $settings = $terminal->settings();
        // Offer the serial already read from the terminal, so push mode works first time
        if ($settings['push_serials'] === '' && ! empty($state['serialNumber'])) {
            $settings['push_serials'] = $state['serialNumber'];
        }

        return view('settings.index', [
            'settings' => $settings,
            'pushLastSeen' => isset($state['push_last_seen']) ? date('Y-m-d H:i:s', (int) $state['push_last_seen']) : null,
            'pushIp' => $state['push_ip'] ?? null,
            'dayStartsAt' => WorkDay::start(),
        ]);
    }

    /** When a working day begins, so night shifts stay on one report row. */
    public function dayStart(Request $request)
    {
        $data = $request->validateWithBag('workday', [
            'day_starts_at' => ['required', 'date_format:H:i', 'before_or_equal:'.WorkDay::LATEST],
        ], [
            'day_starts_at.before_or_equal' => 'Choose a time between 00:00 and '.WorkDay::LATEST.'.',
        ]);

        $before = WorkDay::start();
        $after = $data['day_starts_at'];
        if ($before === $after) {
            return redirect()->to(route('settings').'#working-day')->with('success', "The working day already starts at {$after}.");
        }

        WorkDay::save($after);
        ActivityLog::record('settings', 'settings.day_start', "Changed when the working day starts from {$before} to {$after}",
            ['day_starts_at' => ['from' => $before, 'to' => $after]]);

        $note = $after === WorkDay::DEFAULT
            ? 'Days now run from midnight to midnight.'
            : "Punches before {$after} now count towards the previous day.";

        return redirect()->to(route('settings').'#working-day')->with('success', "Saved. {$note}");
    }

    public function update(Request $request, Terminal $terminal, AttendanceStore $store)
    {
        $values = $this->validated($request);
        $extra = $request->validate([
            'mode' => ['required', Rule::in(Terminal::MODES)],
            'push_serials' => ['nullable', 'string', 'max:500', 'regex:/^[A-Za-z0-9,\s]*$/', 'required_if:mode,push'],
        ], [
            'push_serials.required_if' => 'Enter the terminal\'s serial number to use push mode.',
            'push_serials.regex' => 'Serial numbers may contain only letters and digits, separated by commas.',
        ]);
        $values['mode'] = $extra['mode'];
        $values['push_serials'] = implode(',', array_filter(array_map('trim', preg_split('/[\s,]+/', (string) ($extra['push_serials'] ?? '')))));

        $before = $terminal->settings();

        // Saved device details describe the old terminal if the address changed
        if ($terminal->saveSettings($values)) {
            $store->clearDeviceState();
        }
        Cache::forget('device-status');

        $changes = ActivityLog::changes($before, $values);
        if (isset($changes['comm_key'])) {
            $changes['comm_key'] = 'changed';   // a password: never stored in the log
        }
        if ($changes) {
            ActivityLog::record('settings', 'settings.updated', 'Changed the terminal connection: '.implode(', ', array_keys($changes)), $changes);
        }

        return redirect()->route('settings')->with('success', 'Connection settings saved. The website, listener and scheduled sync now use them.');
    }

    /** Tries the values typed in the form, before they are saved. */
    public function test(Request $request, Terminal $terminal)
    {
        $s = $this->validated($request);
        $s['timeout_sec'] = min($s['timeout_sec'], 30);

        $t0 = microtime(true);
        $zk = $terminal->connect($s);
        $latencyMs = (int) round((microtime(true) - $t0) * 1000);

        ActivityLog::record('device', 'device.test', ($zk ? 'Connection test succeeded' : 'Connection test failed')." for {$s['ip']}:{$s['port']} (".strtoupper($s['protocol']).')',
            ['ip' => $s['ip'], 'port' => $s['port'], 'protocol' => $s['protocol'], 'latency_ms' => $latencyMs]);

        if (! $zk) {
            return response()->json([
                'success' => false,
                'message' => "Connection failed to {$s['ip']}:{$s['port']} via ".strtoupper($s['protocol'])." (timeout {$s['timeout_sec']}s). Check the IP address, network, port or firewall.",
                'latency_ms' => $latencyMs,
            ]);
        }

        $result = [
            'success' => true,
            'latency_ms' => $latencyMs,
            'protocol' => strtoupper($zk->protocol),
            'deviceName' => $zk->deviceName() ?: 'ZKTeco terminal',
            'serialNumber' => $zk->serialNumber() ?: 'Unknown',
            'version' => $zk->version() ?: 'Unknown',
            'deviceTime' => $zk->getTime() ?: 'Unknown',
        ];
        $result['message'] = "Connected to {$result['deviceName']} via {$result['protocol']}.";
        Terminal::close($zk);

        return response()->json($result);
    }

    private function validated(Request $request): array
    {
        $v = $request->validate([
            // Only addresses on the local network: the terminal is never on the internet.
            'ip' => ['required', 'ip', function ($attr, $value, $fail) {
                if (filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE) !== false) {
                    $fail('Use the terminal\'s local network address, such as 192.168.1.5.');
                }
            }],
            'port' => ['required', 'integer', 'between:1,65535'],
            'protocol' => ['required', Rule::in(Terminal::PROTOCOLS)],
            'timeout_sec' => ['required', 'integer', 'between:1,60'],
            'comm_key' => ['nullable', 'integer', 'min:0'],
        ]);
        $v['comm_key'] = (int) ($v['comm_key'] ?? 0);
        $v['port'] = (int) $v['port'];
        $v['timeout_sec'] = (int) $v['timeout_sec'];

        return $v;
    }
}
