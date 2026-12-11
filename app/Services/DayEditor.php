<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

/**
 * Manual In / Out times for one person on one working day. Used by the Edit In / Out
 * dialog and the write API, so both check, save, log and notify webhooks the same way.
 */
class DayEditor
{
    public const FIELDS = ['in' => 'In', 'out' => 'Out', 'in_2' => 'In 2', 'out_2' => 'Out 2'];

    public function __construct(
        private AttendanceStore $store,
        private MonthlyReportBuilder $reports,
        private WebhookDispatcher $webhooks,
    ) {}

    /**
     * @param  array<string, ?string>  $values  in / out / in_2 / out_2 as "HH:MM" or empty
     * @return array{changed: bool, user_id: string, name: string, date: string, before: array<string, string>, after: array<string, string>, message: string}
     *
     * @throws ValidationException
     */
    public function save(string $userId, string $date, array $values, string $reason, string $editedBy): array
    {
        $name = $this->reports->employeeOptions()[$userId] ?? null;
        if ($name === null) {
            throw ValidationException::withMessages(['user_id' => 'Choose an employee from the list.']);
        }

        $times = $this->orderedTimes($values);
        $result = $this->store->replaceDay($userId, $date, $times);
        $before = self::fieldsFor($result['before']);
        $after = self::fieldsFor($result['after']);

        if ($result['before'] === $result['after']) {
            return ['changed' => false, 'user_id' => $userId, 'name' => $name, 'date' => $date, 'before' => $before, 'after' => $after,
                'message' => "No change: {$name}'s times on {$date} were already set like this."];
        }

        $summary = [];
        foreach (self::FIELDS as $key => $label) {
            if ($before[$key] !== $after[$key]) {
                $summary[] = "{$label} ".($before[$key] ?: '—').' → '.($after[$key] ?: '—');
            }
        }
        ActivityLog::record('attendance', 'attendance.edited',
            "Changed {$name} (#{$userId}) on {$date}: ".implode(', ', $summary),
            [
                'employee' => "{$name} (#{$userId})",
                'date' => $date,
                'reason' => $reason,
                'before' => $before,
                'after' => $after,
                'punches_before' => $result['before'],
                'punches_after' => $result['after'],
            ],
            "{$userId}|{$date}");

        // Integrations get the corrected day, so payroll never keeps the old times
        $this->webhooks->dispatchAfterResponse('attendance.edited', [
            $this->reports->summarizeUserDay($userId, $name, $date) + [
                'source' => 'manual',
                'punch_times' => $result['after'],
                'previous' => $before,
                'reason' => $reason,
                'edited_by' => $editedBy,
                'device_serial' => $this->store->deviceState()['serialNumber'] ?? null,
            ],
        ]);

        return ['changed' => true, 'user_id' => $userId, 'name' => $name, 'date' => $date, 'before' => $before, 'after' => $after,
            'message' => "Saved {$name}'s times for {$date}."];
    }

    /**
     * The report's In / Out / In 2 / Out 2 for a day's punch times ("HH:MM", oldest first).
     *
     * @return array{in: string, out: string, in_2: string, out_2: string}
     */
    public static function fieldsFor(array $times): array
    {
        $count = count($times);

        return [
            'in' => $times[0] ?? '',
            'out' => $times[1] ?? '',
            'in_2' => $times[2] ?? '',
            'out_2' => $count >= 4 ? $times[$count - 1] : '',
        ];
    }

    /**
     * The filled boxes, which must run In → Out → In 2 → Out 2 without gaps, each later than the one before.
     *
     * @return list<string>
     */
    private function orderedTimes(array $values): array
    {
        $times = [];
        $gap = null;
        foreach (self::FIELDS as $key => $label) {
            $value = $values[$key] ?? null;
            if ($value === null || $value === '') {
                $gap ??= $label;

                continue;
            }
            if ($gap !== null) {
                throw ValidationException::withMessages([$key => "Fill in {$gap} before {$label}."]);
            }
            // After midnight counts as later when the working day starts after 00:00
            if ($times && WorkDay::sortKey($value) <= WorkDay::sortKey(end($times))) {
                throw ValidationException::withMessages([$key => "{$label} must be later than ".end($times).'.']);
            }
            $times[] = $value;
        }

        return $times;
    }
}
