<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Builds the summarized per-employee monthly attendance report used by both the web view and Excel export.
 */
class MonthlyReportBuilder
{
    public const DEFAULT_LATE_AFTER = '09:30';

    public const DEFAULT_EARLY_OUT_BEFORE = '17:00';

    /** @var array<string, array<string, true>> user_id => [Y-m-d => true] for days with a manual punch */
    private array $manualDays = [];

    /**
     * All employees enrolled on the terminal or present in saved attendance logs, sorted by name.
     *
     * @return array<string, string> Map of user_id => display name
     */
    public function employeeOptions(): array
    {
        $options = [];
        $deleted = DB::table('employees')->whereNotNull('deleted_at')->pluck('user_id')->flip();
        foreach (DB::table('employees')->where('on_device', true)->whereNull('deleted_at')->get(['user_id', 'name']) as $row) {
            $options[(string) $row->user_id] = $row->name ?: 'No name on device';
        }

        $withPunches = DB::table('attendance_logs as a')
            ->leftJoin('employees as e', 'e.user_id', '=', 'a.user_id')
            ->selectRaw("a.user_id, MAX(COALESCE(NULLIF(e.name, ''), a.employee_name)) AS name")
            ->groupBy('a.user_id')
            ->get();

        foreach ($withPunches as $row) {
            if (isset($deleted[(string) $row->user_id])) {
                continue;
            }
            $options[(string) $row->user_id] ??= $row->name ?: 'No name on device';
        }

        uasort($options, 'strcasecmp');

        return $options;
    }

    /**
     * Available YYYY-MM months (punch months merged with the last 12 months), newest first.
     *
     * @return array<string, int> Map of YYYY-MM => punch count
     */
    public function monthOptions(): array
    {
        $counts = DB::table('attendance_logs')
            ->selectRaw("DATE_FORMAT(punch_time, '%Y-%m') AS month, COUNT(*) AS total")
            ->groupBy('month')
            ->pluck('total', 'month')
            ->map(fn ($v) => (int) $v)
            ->all();

        $cursor = now()->startOfMonth();
        for ($i = 0; $i < 12; $i++) {
            $key = $cursor->format('Y-m');
            $counts[$key] ??= 0;
            $cursor->subMonth();
        }

        krsort($counts);

        return $counts;
    }

    /**
     * Generates the monthly summarized report structure.
     *
     * @return array{
     *     month: string,
     *     month_label: string,
     *     period_label: string,
     *     late_after: ?string,
     *     early_out_before: ?string,
     *     employees: list<array{
     *         user_id: string,
     *         name: string,
     *         present_days: int,
     *         absent_days: int,
     *         off_days: int,
     *         late_days: int,
     *         total_late_minutes: int,
     *         total_late: string,
     *         rows: list<array{
     *             date: string,
     *             day: string,
     *             is_weekend: bool,
     *             pr_ab: string,
     *             in: string,
     *             out: string,
     *             in_2: string,
     *             out_2: string,
     *             late: string,
     *             late_minutes: int
     *         }>
     *     }>
     * }
     */
    public function build(
        string $month,
        ?string $userId = null,
        ?string $lateAfter = self::DEFAULT_LATE_AFTER,
        ?string $earlyOutBefore = self::DEFAULT_EARLY_OUT_BEFORE,
        ?int $page = null,
        int $perPage = 1,
        ?string $fromDate = null,
        ?string $toDate = null,
    ): array {
        $monthStart = $this->parseMonth($month);
        $parsedFrom = $this->parseDate($fromDate);
        $parsedTo = $this->parseDate($toDate);
        $isCustomRange = $parsedFrom !== null || $parsedTo !== null;

        if ($isCustomRange) {
            $start = $parsedFrom ?? $parsedTo->copy()->startOfMonth();
            $end = $parsedTo ?? $parsedFrom->copy()->endOfMonth();
            if ($start->gt($end)) {
                [$start, $end] = [$end, $start];
            }
            if ($start->diffInDays($end) > 366) {
                $end = $start->copy()->addDays(366);
            }
            $monthLabel = $start->format('d M Y').' – '.$end->format('d M Y');
        } else {
            $start = $monthStart;
            $end = $monthStart->copy()->endOfMonth();
            $monthLabel = $start->format('F Y');
        }

        $lateAfterNorm = $this->normalizeTime($lateAfter);
        $earlyOutNorm = $this->normalizeTime($earlyOutBefore);
        $lateAfterMins = $this->toMinutes($lateAfterNorm);
        $earlyOutMins = $this->toMinutes($earlyOutNorm);

        $allEmployees = $this->employeeOptions();
        $userId = $userId !== null && trim($userId) !== '' ? trim($userId) : null;

        if ($userId !== null) {
            $targetEmployees = [$userId => $allEmployees[$userId] ?? "Employee #{$userId}"];
        } else {
            $targetEmployees = $allEmployees;
        }

        $totalEmployees = count($targetEmployees);
        $pagination = null;
        if ($page !== null) {
            $perPage = max(1, $perPage);
            $lastPage = max(1, (int) ceil($totalEmployees / $perPage));
            $currentPage = max(1, min($page, $lastPage));
            $offset = ($currentPage - 1) * $perPage;
            $targetEmployees = array_slice($targetEmployees, $offset, $perPage, true);
            $pagination = [
                'total' => $totalEmployees,
                'per_page' => $perPage,
                'current_page' => $currentPage,
                'last_page' => $lastPage,
                'from' => $totalEmployees > 0 ? $offset + 1 : 0,
                'to' => $totalEmployees > 0 ? $offset + count($targetEmployees) : 0,
            ];
        }

        $punchesByUserDate = $this->loadPunches($start, $end, array_map('strval', array_keys($targetEmployees)));

        $employees = [];
        foreach ($targetEmployees as $empId => $empName) {
            $employees[] = $this->buildEmployeeReport(
                (string) $empId,
                $empName,
                $start,
                $end,
                $punchesByUserDate[(string) $empId] ?? [],
                $lateAfterMins,
                $earlyOutMins,
            );
        }

        return [
            'month' => $monthStart->format('Y-m'),
            'from_date' => $start->format('Y-m-d'),
            'to_date' => $end->format('Y-m-d'),
            'is_custom_range' => $isCustomRange,
            'month_label' => $monthLabel,
            'period_label' => $start->format('d/m/Y').' - '.$end->format('d/m/Y'),
            'late_after' => $lateAfterNorm,
            'early_out_before' => $earlyOutNorm,
            'employees' => $employees,
            'pagination' => $pagination,
        ];
    }

    private function parseDate(?string $value): ?Carbon
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
            return null;
        }
        try {
            $parsed = Carbon::createFromFormat('Y-m-d', $trimmed);

            return $parsed && $parsed->format('Y-m-d') === $trimmed ? $parsed->startOfDay() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function parseMonth(string $month): Carbon
    {
        if (preg_match('/^\d{4}-\d{2}$/', trim($month))) {
            try {
                return Carbon::createFromFormat('Y-m-d', trim($month).'-01')->startOfDay();
            } catch (\Throwable) {
                // Fall through to current month
            }
        }

        return now()->startOfMonth()->startOfDay();
    }

    /**
     * Punches grouped by working day (see WorkDay), as minutes from that day's midnight.
     *
     * @param  list<string>  $userIds
     * @return array<string, array<string, list<int>>> user_id => [Y-m-d => [552, 1031, ...]]
     */
    private function loadPunches(Carbon $start, Carbon $end, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $query = DB::table('attendance_logs')
            ->select(['user_id', 'punch_time', 'source'])
            ->whereBetween('punch_time', [
                WorkDay::bounds($start->format('Y-m-d'))[0],
                WorkDay::bounds($end->format('Y-m-d'))[1],
            ])
            ->whereIn('user_id', $userIds)
            ->orderBy('punch_time');

        $grouped = [];
        $this->manualDays = [];
        foreach ($query->get() as $row) {
            $ts = (string) $row->punch_time;
            $date = WorkDay::dateOf($ts);
            $grouped[(string) $row->user_id][$date][] = WorkDay::minutes($date, $ts);
            if ($row->source === 'manual') {
                $this->manualDays[(string) $row->user_id][$date] = true;
            }
        }

        return $grouped;
    }

    /**
     * Computes the single-day attendance summary row for one employee from saved DB punches.
     *
     * @return array<string, mixed>
     */
    public function summarizeUserDay(
        string $userId,
        ?string $employeeName,
        string $isoDate,
        ?string $lateAfter = self::DEFAULT_LATE_AFTER,
        ?string $earlyOutBefore = self::DEFAULT_EARLY_OUT_BEFORE,
    ): array {
        $date = Carbon::createFromFormat('Y-m-d', $isoDate)->startOfDay();
        $punches = DB::table('attendance_logs')
            ->where('user_id', $userId)
            ->whereBetween('punch_time', WorkDay::bounds($isoDate))
            ->orderBy('punch_time')
            ->pluck('punch_time')
            ->map(fn ($ts) => WorkDay::minutes($isoDate, (string) $ts))
            ->all();

        $row = $this->buildDayRow(
            $date,
            $punches,
            $this->toMinutes($this->normalizeTime($lateAfter)),
            $this->toMinutes($this->normalizeTime($earlyOutBefore)),
        );

        return [
            'user_id' => $userId,
            'employee_name' => $employeeName ?: ($this->employeeOptions()[$userId] ?? ''),
            'date' => $row['date'],
            'day' => $row['day'],
            'pr_ab' => $row['pr_ab'],
            'in' => $row['in'],
            'out' => $row['out'],
            'in_2' => $row['in_2'],
            'out_2' => $row['out_2'],
            'late' => $row['late'],
        ];
    }

    private function buildEmployeeReport(
        string $userId,
        string $name,
        Carbon $start,
        Carbon $end,
        array $punchesByDate,
        ?int $lateAfterMins,
        ?int $earlyOutMins,
    ): array {
        $rows = [];
        $present = 0;
        $absent = 0;
        $off = 0;
        $lateDays = 0;
        $totalLateMins = 0;

        for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
            $isoDate = $date->format('Y-m-d');
            $row = $this->buildDayRow($date, $punchesByDate[$isoDate] ?? [], $lateAfterMins, $earlyOutMins);
            $row['iso_date'] = $isoDate;
            $row['edited'] = isset($this->manualDays[$userId][$isoDate]);

            if ($row['pr_ab'] === 'Pr') {
                $present++;
            } elseif ($row['is_future']) {
                // Days still to come are neither absent nor off
            } elseif ($row['pr_ab'] === 'Ab') {
                $absent++;
            } else {
                $off++;
            }

            if ($row['late_minutes'] > 0) {
                $lateDays++;
                $totalLateMins += $row['late_minutes'];
            }

            $rows[] = $row;
        }

        return [
            'user_id' => $userId,
            'name' => $name,
            'present_days' => $present,
            'absent_days' => $absent,
            'off_days' => $off,
            'late_days' => $lateDays,
            'total_late_minutes' => $totalLateMins,
            'total_late' => $this->formatMinutes($totalLateMins),
            'rows' => $rows,
        ];
    }

    /**
     * @param  list<int>  $punches  Minutes from the day's midnight, oldest first (past 1440 = after midnight)
     */
    private function buildDayRow(
        Carbon $date,
        array $punches,
        ?int $lateAfterMins,
        ?int $earlyOutMins,
    ): array {
        $dayOfWeek = $date->dayOfWeek;
        $isWeekend = $dayOfWeek === Carbon::SATURDAY || $dayOfWeek === Carbon::SUNDAY;

        $dayLabel = match ($dayOfWeek) {
            Carbon::SATURDAY => 'Saturday',
            Carbon::SUNDAY => 'Sunday',
            default => 'Working Day',
        };

        $count = count($punches);
        $hasPunch = $count > 0;
        // A day that hasn't happened yet can't be missed: show "-", not absent
        $isFuture = $date->copy()->startOfDay()->gt(WorkDay::today());
        $prAb = $hasPunch ? 'Pr' : ($isWeekend || $isFuture ? '-' : 'Ab');

        $clock = fn (?int $m) => $m === null ? '00:00' : $this->formatMinutes(((int) $m) % 1440);
        $in = $clock($punches[0] ?? null);
        $out = $clock($punches[1] ?? null);
        $in2 = $clock($punches[2] ?? null);
        $out2 = $clock($count >= 4 ? $punches[$count - 1] : null);

        $lateMins = 0;
        if (! $isWeekend && $hasPunch) {
            if ($lateAfterMins !== null && $punches[0] > $lateAfterMins) {
                $lateMins += ($punches[0] - $lateAfterMins);
            }
            if ($earlyOutMins !== null && $count >= 2) {
                // Minutes past midnight count past 1440, so leaving at 02:00 is never "early"
                $outMins = $count >= 4 ? $punches[$count - 1] : $punches[1];
                if ($outMins < $earlyOutMins) {
                    $lateMins += ($earlyOutMins - $outMins);
                }
            }
        }

        return [
            'date' => $date->format('d/m/Y'),
            'day' => $dayLabel,
            'is_weekend' => $isWeekend,
            'is_future' => $isFuture,
            'pr_ab' => $prAb,
            'in' => $in,
            'out' => $out,
            'in_2' => $in2,
            'out_2' => $out2,
            'late' => $this->formatMinutes($lateMins),
            'late_minutes' => $lateMins,
        ];
    }

    private function normalizeTime(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);
        if (! preg_match('/^(\d{1,2}):(\d{2})$/', $trimmed, $m)) {
            return null;
        }
        $h = (int) $m[1];
        $min = (int) $m[2];
        if ($h > 23 || $min > 59) {
            return null;
        }

        return sprintf('%02d:%02d', $h, $min);
    }

    private function toMinutes(?string $hhmm): ?int
    {
        if ($hhmm === null || ! preg_match('/^(\d{2}):(\d{2})$/', $hhmm, $m)) {
            return null;
        }

        return ((int) $m[1]) * 60 + ((int) $m[2]);
    }

    private function formatMinutes(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
}
