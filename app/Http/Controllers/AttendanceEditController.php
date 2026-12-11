<?php

namespace App\Http\Controllers;

use App\Services\ActivityLog;
use App\Services\AttendanceStore;
use App\Services\MonthlyReportBuilder;
use App\Services\WebhookDispatcher;
use App\Services\WorkDay;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Manual In / Out times for one person on one day (administrators only).
 * The four boxes match the Monthly Report: In, Out, In 2 and Out 2.
 */
class AttendanceEditController extends Controller
{
    private const FIELDS = ['in' => 'In', 'out' => 'Out', 'in_2' => 'In 2', 'out_2' => 'Out 2'];

    /** The day's punches, and the In / Out values the report shows for them. */
    public function show(Request $request, AttendanceStore $store, MonthlyReportBuilder $reports)
    {
        $data = $request->validate([
            'user_id' => ['required', 'string', 'max:24'],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);
        $punches = $store->dayPunches($data['user_id'], $data['date']);

        return response()->json([
            'user_id' => $data['user_id'],
            'name' => $reports->employeeOptions()[$data['user_id']] ?? null,
            'date' => $data['date'],
            'punches' => array_map(fn ($p) => ['time' => substr($p['time'], 11, 5), 'source' => $p['source'], 'method' => $p['method']], $punches),
            'fields' => $this->fieldsFor(array_map(fn ($p) => substr($p['time'], 11, 5), $punches)),
        ]);
    }

    public function update(Request $request, AttendanceStore $store, MonthlyReportBuilder $reports, WebhookDispatcher $webhooks)
    {
        $employees = $reports->employeeOptions();
        $data = $request->validate([
            'user_id' => ['required', 'string', 'max:24', function ($attr, $value, $fail) use ($employees) {
                if (! array_key_exists($value, $employees)) {
                    $fail('Choose an employee from the list.');
                }
            }],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'in' => ['nullable', 'date_format:H:i'],
            'out' => ['nullable', 'date_format:H:i'],
            'in_2' => ['nullable', 'date_format:H:i'],
            'out_2' => ['nullable', 'date_format:H:i'],
            'reason' => ['required', 'string', 'max:255'],
        ], [
            'date.before_or_equal' => 'You can only edit today or earlier days.',
            'reason.required' => 'Give a reason for the change. It is saved in the activity log.',
        ]);

        $times = $this->orderedTimes($data);
        $userId = $data['user_id'];
        $date = $data['date'];

        $result = $store->replaceDay($userId, $date, $times);
        $before = $this->fieldsFor($result['before']);
        $after = $this->fieldsFor($result['after']);

        $name = $employees[$userId];
        if ($result['before'] === $result['after']) {
            return back()->with('success', "No change: {$name}'s times on {$date} were already set like this.");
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
                'reason' => $data['reason'],
                'before' => $before,
                'after' => $after,
                'punches_before' => $result['before'],
                'punches_after' => $result['after'],
            ],
            "{$userId}|{$date}");

        // Integrations get the corrected day, so payroll never keeps the old times
        $webhooks->dispatchAfterResponse('attendance.edited', [
            $reports->summarizeUserDay($userId, $name, $date) + [
                'source' => 'manual',
                'punch_times' => $result['after'],
                'previous' => $before,
                'reason' => $data['reason'],
                'edited_by' => $request->user()->name,
                'device_serial' => $store->deviceState()['serialNumber'] ?? null,
            ],
        ]);

        return back()->with('success', "Saved {$name}'s times for {$date}.");
    }

    /**
     * The filled boxes, which must run In → Out → In 2 → Out 2 without gaps, each later than the one before.
     *
     * @return list<string>
     */
    private function orderedTimes(array $data): array
    {
        $times = [];
        $gap = null;
        foreach (self::FIELDS as $key => $label) {
            $value = $data[$key] ?? null;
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

    /**
     * The report's In / Out / In 2 / Out 2 for a day's punch times ("HH:MM", oldest first).
     *
     * @return array{in: string, out: string, in_2: string, out_2: string}
     */
    private function fieldsFor(array $times): array
    {
        $count = count($times);

        return [
            'in' => $times[0] ?? '',
            'out' => $times[1] ?? '',
            'in_2' => $times[2] ?? '',
            'out_2' => $count >= 4 ? $times[$count - 1] : '',
        ];
    }
}
