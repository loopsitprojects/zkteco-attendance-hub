<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use ZKLib;

/**
 * Storage shared by the website, the real-time listener and scheduled sync.
 * Everything saved here was read from the terminal; missing values stay missing.
 */
class AttendanceStore
{
    public const VERIFY_LABELS = [1 => 'Fingerprint', 2 => 'Password', 3 => 'Card'];

    public function deviceState(): array
    {
        return DB::table('device_state')->pluck('value', 'key')->all();
    }

    public function saveDeviceState(array $values): void
    {
        $now = now()->format('Y-m-d H:i:s');
        $rows = [];
        foreach ($values as $key => $value) {
            $rows[] = ['key' => $key, 'value' => (string) $value, 'updated_at' => $now];
        }
        if ($rows) {
            DB::table('device_state')->upsert($rows, ['key'], ['value', 'updated_at']);
        }
    }

    public function clearDeviceState(): void
    {
        DB::table('device_state')->delete();
    }

    /**
     * Saves what the connected terminal reports. A value it fails to return leaves the
     * previously saved one in place. Identity fields are only re-read when $full is true
     * or when none are saved yet, since each one is a network round trip.
     */
    public function refreshDevice(ZKLib $zk, bool $full = false): array
    {
        $values = ['last_seen' => now()->format('Y-m-d H:i:s')];

        if ($full || empty($this->deviceState()['serialNumber'])) {
            $identity = [
                'deviceName' => $zk->deviceName(),
                'serialNumber' => $zk->serialNumber(),
                'version' => $zk->version(),
                'osversion' => $zk->osversion(),
                'platform' => $zk->platform(),
                'fmVersion' => $zk->fmVersion(),
                'workCode' => $zk->workCode(),
                'ssr' => $zk->ssr(),
                'pinWidth' => $zk->pinWidth(),
                'faceFunction' => $zk->faceFunctionOn(),
            ];
            $values += array_filter($identity, fn ($v) => $v !== '' && $v !== false && $v !== null);
        }

        $sizes = $zk->getSizes();
        if ($sizes) {
            $values['sizes'] = json_encode($sizes);
            $values['sizes_at'] = $values['last_seen'];
        }

        $this->saveDeviceState($values);

        return $this->deviceState();
    }

    /**
     * Stores the terminal's complete user list. Pass only a complete download: anyone
     * missing from it is marked as no longer on the device. Their saved name is kept so
     * their old punches stay labelled. Passwords are deliberately not stored.
     *
     * @return list<array<string, mixed>> New or changed employee records
     */
    public function saveEmployees(array $users): array
    {
        $before = DB::table('employees')->get(['user_id', 'name', 'role', 'card', 'group_name'])->keyBy('user_id');

        DB::table('employees')->update(['on_device' => false]);

        $now = now()->format('Y-m-d H:i:s');
        $rows = [];
        $changed = [];
        foreach ($users as $uid => $u) {
            $userId = (string) $u[0];
            $name = trim(mb_scrub((string) $u[1], 'UTF-8'));
            $role = (int) $u[4];
            $card = (string) $u[2];
            $group = (string) ($u[6] ?? '');
            $rows[] = [$userId, (int) $uid, $name, $role, $card, $group, 1, $now];

            $prev = $before->get($userId);
            $effectiveName = $name !== '' ? $name : ($prev->name ?? '');
            if (! $prev || $prev->name !== $effectiveName || (int) $prev->role !== $role || (string) $prev->card !== $card || (string) $prev->group_name !== $group) {
                $changed[] = [
                    'user_id' => $userId,
                    'employee_name' => $effectiveName,
                    'role' => $role,
                    'card' => $card,
                    'group_name' => $group,
                ];
            }
        }

        $this->bulkUpsert('employees',
            ['user_id', 'device_uid', 'name', 'role', 'card', 'group_name', 'on_device', 'updated_at'],
            $rows,
            "device_uid = VALUES(device_uid),
             name = COALESCE(NULLIF(VALUES(name), ''), employees.name),
             role = VALUES(role), card = VALUES(card), group_name = VALUES(group_name),
             on_device = 1, updated_at = VALUES(updated_at)");

        return $changed;
    }

    public function employeeNames(): array
    {
        return DB::table('employees')->whereNotNull('name')->where('name', '!=', '')->pluck('name', 'user_id')->all();
    }

    public static function verifyLabel($code): string
    {
        return self::VERIFY_LABELS[(int) $code] ?? 'Unknown';
    }

    /**
     * Saves downloaded logs, pairing each person's punches per day into Check In / Check Out
     * when the terminal doesn't record a state. Returns the saved rows. Caller owns the transaction.
     *
     * @param  list<array<string, mixed>>|null  $inserted  Populated with genuinely new records only
     */
    public function saveLogs(array $logs, array $names, ?array &$inserted = null): array
    {
        $existing = $this->existingPunchKeys(array_map(fn ($l) => (string) $l[3], $logs));

        $byUserDate = [];
        foreach ($logs as $l) {
            $byUserDate[(string) $l[1]][substr($l[3], 0, 10)][] = $l;
        }

        $now = now()->format('Y-m-d H:i:s');
        $rows = [];
        $saved = [];
        $inserted = [];
        foreach ($byUserDate as $userId => $dates) {
            $userId = (string) $userId;
            $name = $names[$userId] ?? null;
            foreach ($dates as $punches) {
                usort($punches, fn ($a, $b) => strcmp($a[3], $b[3]));
                foreach ($punches as $seq => $p) {
                    $rawPunch = isset($p[4]) ? (int) $p[4] : 255;
                    $state = match (true) {
                        $rawPunch === 0 => 'CHECK IN',
                        $rawPunch === 1 => 'CHECK OUT',
                        default => $seq === 0 ? 'CHECK IN' : 'CHECK OUT',
                    };
                    $method = self::verifyLabel($p[2]);
                    $rows[] = [$userId, $name, $state, $method, (int) $p[2], $rawPunch, $p[3], 'device', $now];
                    $saved[] = ['user_id' => $userId, 'name' => $name, 'state' => $state, 'method' => $method, 'time' => $p[3]];

                    if (! isset($existing[$userId.'|'.$p[3]])) {
                        $inserted[] = [
                            'user_id' => $userId,
                            'employee_name' => $name,
                            'punch_state' => $state,
                            'verify_type' => $method,
                            'raw_status' => (int) $p[2],
                            'raw_punch' => $rawPunch,
                            'punch_time' => $p[3],
                            'source' => 'device',
                        ];
                    }
                }
            }
        }

        $this->bulkUpsert('attendance_logs',
            ['user_id', 'employee_name', 'punch_state', 'verify_type', 'raw_status', 'raw_punch', 'punch_time', 'source', 'created_at'],
            $rows,
            self::LOG_UPDATES);

        return $saved;
    }

    /** Labels a live punch: the person's first punch of the day is a Check In. */
    public function liveState(string $userId, string $time, int $punch): string
    {
        if ($punch === 0) {
            return 'CHECK IN';
        }
        if ($punch === 1) {
            return 'CHECK OUT';
        }
        $hasPunched = DB::table('attendance_logs')
            ->where('user_id', $userId)
            ->whereDate('punch_time', substr($time, 0, 10))
            ->where('punch_time', '<', $time)
            ->exists();

        return $hasPunched ? 'CHECK OUT' : 'CHECK IN';
    }

    /** Inserts or updates one punch and returns its row id, which stays stable across re-syncs. */
    public function savePunch(string $userId, ?string $name, string $state, string $method, int $status, int $punch, string $time, string $source): int
    {
        $this->bulkUpsert('attendance_logs',
            ['user_id', 'employee_name', 'punch_state', 'verify_type', 'raw_status', 'raw_punch', 'punch_time', 'source', 'created_at'],
            [[$userId, $name, $state, $method, $status, $punch, $time, $source, now()->format('Y-m-d H:i:s')]],
            self::LOG_UPDATES);

        return (int) DB::table('attendance_logs')->where('user_id', $userId)->where('punch_time', $time)->value('id');
    }

    /** Verify codes in the push (ADMS) protocol differ from the SDK's. */
    public const PUSH_VERIFY_LABELS = [0 => 'Password', 1 => 'Fingerprint', 2 => 'Card', 3 => 'Password', 4 => 'Card', 15 => 'Face'];

    /**
     * Saves punches the terminal pushed: [user id, time, raw state, verify code].
     * Each affected person-day is then re-labelled, so punches arriving late or out
     * of order still get the right Check In / Check Out. Returns how many were saved.
     *
     * @param  list<array<string, mixed>>|null  $inserted  Populated with genuinely new records only
     */
    public function savePushedPunches(array $punches, ?array &$inserted = null): int
    {
        if (! $punches) {
            $inserted = [];

            return 0;
        }
        $existing = $this->existingPunchKeys(array_map(fn ($p) => (string) $p[1], $punches));

        $names = $this->employeeNames();
        $now = now()->format('Y-m-d H:i:s');
        $rows = [];
        $days = [];
        $newTimesByUser = [];
        foreach ($punches as [$userId, $time, $state, $verify]) {
            $rows[] = [$userId, $names[$userId] ?? null, 'CHECK IN', self::PUSH_VERIFY_LABELS[$verify] ?? 'Unknown', $verify, $state, $time, 'push', $now];
            $days[$userId][substr($time, 0, 10)] = true;
            if (! isset($existing[$userId.'|'.$time])) {
                $newTimesByUser[$userId][$time] = true;
            }
        }

        DB::transaction(function () use ($rows, $days) {
            // punch_state is left alone on re-sends; relabelDays sets it below
            $this->bulkUpsert('attendance_logs',
                ['user_id', 'employee_name', 'punch_state', 'verify_type', 'raw_status', 'raw_punch', 'punch_time', 'source', 'created_at'],
                $rows,
                'employee_name = COALESCE(VALUES(employee_name), attendance_logs.employee_name),
                 verify_type = VALUES(verify_type), raw_status = VALUES(raw_status), raw_punch = VALUES(raw_punch)');
            $this->relabelDays($days);
        });

        $inserted = [];
        if ($newTimesByUser !== []) {
            $allNewTimes = array_keys(array_merge(...array_values($newTimesByUser)));
            $savedNew = DB::table('attendance_logs')
                ->whereIn('punch_time', $allNewTimes)
                ->orderBy('punch_time')
                ->get(['user_id', 'employee_name', 'punch_state', 'verify_type', 'raw_status', 'raw_punch', 'punch_time', 'source']);
            foreach ($savedNew as $r) {
                if (isset($newTimesByUser[$r->user_id][$r->punch_time])) {
                    $inserted[] = [
                        'user_id' => (string) $r->user_id,
                        'employee_name' => $r->employee_name,
                        'punch_state' => (string) $r->punch_state,
                        'verify_type' => (string) $r->verify_type,
                        'raw_status' => $r->raw_status !== null ? (int) $r->raw_status : null,
                        'raw_punch' => $r->raw_punch !== null ? (int) $r->raw_punch : null,
                        'punch_time' => (string) $r->punch_time,
                        'source' => (string) $r->source,
                    ];
                }
            }
        }

        return count($rows);
    }

    /**
     * Returns a lookup map of "user_id|punch_time" for punches already stored in the database.
     *
     * @param  list<string>  $times
     * @return array<string, true>
     */
    public function existingPunchKeys(array $times): array
    {
        if ($times === []) {
            return [];
        }

        $existing = [];
        foreach (array_chunk(array_values(array_unique($times)), 500) as $chunk) {
            foreach (DB::table('attendance_logs')->whereIn('punch_time', $chunk)->get(['user_id', 'punch_time']) as $row) {
                $existing[$row->user_id.'|'.$row->punch_time] = true;
            }
        }

        return $existing;
    }

    /** First punch of each listed person-day is a Check In, the rest are Check Outs. */
    public function relabelDays(array $days): void
    {
        foreach ($days as $userId => $dates) {
            foreach (array_keys($dates) as $date) {
                $ids = DB::table('attendance_logs')
                    ->where('user_id', (string) $userId)
                    ->whereBetween('punch_time', ["{$date} 00:00:00", "{$date} 23:59:59"])
                    ->orderBy('punch_time')->pluck('id');
                if ($ids->isEmpty()) {
                    continue;
                }
                DB::table('attendance_logs')->where('id', $ids->first())->update(['punch_state' => 'CHECK IN']);
                DB::table('attendance_logs')->whereIn('id', $ids->slice(1)->all())->update(['punch_state' => 'CHECK OUT']);
            }
        }
    }

    /**
     * Adds or updates one person the terminal reported, without touching anyone else.
     *
     * @return array<string, mixed>|null Record if inserted or changed, null when unchanged
     */
    public function saveEmployee(string $userId, ?string $name, int $role, ?string $card, ?string $group): ?array
    {
        $cleanName = trim(mb_scrub((string) $name, 'UTF-8'));
        $prev = DB::table('employees')->where('user_id', $userId)->first(['name', 'role', 'card', 'group_name']);
        $effectiveName = $cleanName !== '' ? $cleanName : ($prev->name ?? '');

        $this->bulkUpsert('employees',
            ['user_id', 'name', 'role', 'card', 'group_name', 'on_device', 'updated_at'],
            [[$userId, $cleanName, $role, (string) $card, (string) $group, 1, now()->format('Y-m-d H:i:s')]],
            "name = COALESCE(NULLIF(VALUES(name), ''), employees.name),
             role = VALUES(role), card = VALUES(card), group_name = VALUES(group_name),
             on_device = 1, updated_at = VALUES(updated_at)");
        DB::table('attendance_logs')->where('user_id', $userId)->whereNull('employee_name')
            ->update(['employee_name' => DB::raw('(SELECT name FROM employees WHERE employees.user_id = attendance_logs.user_id)')]);

        if ($prev && $prev->name === $effectiveName && (int) $prev->role === $role && (string) $prev->card === (string) $card && (string) $prev->group_name === (string) $group) {
            return null;
        }

        return [
            'user_id' => $userId,
            'employee_name' => $effectiveName,
            'role' => $role,
            'card' => (string) $card,
            'group_name' => (string) $group,
        ];
    }

    private const LOG_UPDATES ="employee_name = COALESCE(VALUES(employee_name), attendance_logs.employee_name),
        punch_state = VALUES(punch_state), verify_type = VALUES(verify_type),
        raw_status = VALUES(raw_status), raw_punch = VALUES(raw_punch)";

    /** INSERT ... ON DUPLICATE KEY UPDATE in chunks; VALUES(col) is the incoming value (works on MySQL and MariaDB). */
    private function bulkUpsert(string $table, array $columns, array $rows, string $updates): void
    {
        $placeholder = '('.implode(',', array_fill(0, count($columns), '?')).')';
        foreach (array_chunk($rows, 500) as $chunk) {
            $sql = "INSERT INTO {$table} (".implode(',', $columns).') VALUES '
                .implode(',', array_fill(0, count($chunk), $placeholder))
                ." ON DUPLICATE KEY UPDATE {$updates}";
            DB::insert($sql, array_merge(...$chunk));
        }
    }
}
