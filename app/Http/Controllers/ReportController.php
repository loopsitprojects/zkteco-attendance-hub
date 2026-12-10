<?php

namespace App\Http\Controllers;

use App\Models\Webhook;
use App\Services\ActivityLog;
use App\Services\AttendanceStore;
use App\Services\MonthlyReportBuilder;
use App\Services\WebhookDispatcher;
use App\Services\XlsxWorkbook;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    public function index(Request $request, MonthlyReportBuilder $builder)
    {
        $employeeOptions = $builder->employeeOptions();
        $monthOptions = $builder->monthOptions();

        [$month, $userId, $lateAfter, $earlyOutBefore, $fromDate, $toDate] = $this->filters($request, $monthOptions);
        $perPage = (int) $request->query('per_page', 1);
        if (! in_array($perPage, [1, 5, 10, 25], true)) {
            $perPage = 1;
        }
        $page = max(1, (int) $request->query('page', 1));

        $report = $builder->build($month, $userId, $lateAfter, $earlyOutBefore, $page, $perPage, $fromDate, $toDate);
        $reportWebhookCount = Webhook::where('active', true)->get()
            ->filter(fn (Webhook $w) => $w->subscribesTo('attendance.report'))
            ->count();

        return view('reports.index', [
            'employeeOptions' => $employeeOptions,
            'monthOptions' => $monthOptions,
            'selectedMonth' => $report['month'],
            'fromDate' => $report['is_custom_range'] ? $report['from_date'] : '',
            'toDate' => $report['is_custom_range'] ? $report['to_date'] : '',
            'selectedUserId' => $userId ?? '',
            'lateAfter' => $report['late_after'] ?? '',
            'earlyOutBefore' => $report['early_out_before'] ?? '',
            'perPage' => $perPage,
            'report' => $report,
            'reportWebhookCount' => $reportWebhookCount,
        ]);
    }

    public function export(Request $request, MonthlyReportBuilder $builder, XlsxWorkbook $xlsx)
    {
        $monthOptions = $builder->monthOptions();
        [$month, $userId, $lateAfter, $earlyOutBefore, $fromDate, $toDate] = $this->filters($request, $monthOptions);
        $report = $builder->build($month, $userId, $lateAfter, $earlyOutBefore, null, 1, $fromDate, $toDate);

        $slug = $userId !== null && isset($report['employees'][0])
            ? preg_replace('/[^0-9A-Za-z_-]+/', '_', $report['employees'][0]['name'] ?: $userId)
            : 'all_employees';
        $periodSlug = $report['is_custom_range']
            ? "{$report['from_date']}_to_{$report['to_date']}"
            : $report['month'];

        $format = strtolower((string) $request->query('format', 'xlsx')) === 'csv' ? 'csv' : 'xlsx';
        $who = $userId !== null ? ($report['employees'][0]['name'] ?? $userId)." (#{$userId})" : 'all employees';
        ActivityLog::record('export', 'report.exported', "Downloaded the monthly report for {$report['month_label']}, {$who}, as ".strtoupper($format),
            ['period' => $report['period_label'], 'employee' => $who, 'format' => $format]);

        if ($format === 'csv') {
            $filename = "summarized_attendance_{$periodSlug}_{$slug}.csv";

            return response()->streamDownload(function () use ($report) {
                $fp = fopen('php://output', 'w');
                fwrite($fp, "\xEF\xBB\xBF");
                fputcsv($fp, ['Number', 'Name', 'Date', 'Day', 'Pr/Ab', 'In', 'Out', 'In 2', 'Out 2', 'Late']);
                foreach ($report['employees'] as $emp) {
                    foreach ($emp['rows'] as $row) {
                        fputcsv($fp, array_map([self::class, 'csvSafe'], [
                            $emp['user_id'],
                            $emp['name'],
                            $row['date'],
                            $row['day'],
                            $row['pr_ab'],
                            $row['in'],
                            $row['out'],
                            $row['in_2'],
                            $row['out_2'],
                            $row['late'],
                        ]));
                    }
                }
                fclose($fp);
            }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        $path = $xlsx->createMonthlyReport($report);
        $filename = "summarized_attendance_{$periodSlug}_{$slug}.xlsx";

        return response()->download($path, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    public function push(Request $request, MonthlyReportBuilder $builder, WebhookDispatcher $webhooks, AttendanceStore $store)
    {
        $subscribed = Webhook::where('active', true)->get()
            ->filter(fn (Webhook $w) => $w->subscribesTo('attendance.report'));

        if ($subscribed->isEmpty()) {
            return back()->with('error', 'No active webhooks are subscribed to "attendance.report". Enable it under Webhooks first.');
        }

        $monthOptions = $builder->monthOptions();
        [$month, $userId, $lateAfter, $earlyOutBefore, $fromDate, $toDate] = $this->filters($request, $monthOptions);
        $report = $builder->build($month, $userId, $lateAfter, $earlyOutBefore, null, 1, $fromDate, $toDate);
        $serial = $store->deviceState()['serialNumber'] ?? null;

        $records = [];
        foreach ($report['employees'] as $emp) {
            foreach ($emp['rows'] as $row) {
                $records[] = [
                    'user_id' => $emp['user_id'],
                    'employee_name' => $emp['name'],
                    'date' => $row['date'],
                    'day' => $row['day'],
                    'pr_ab' => $row['pr_ab'],
                    'in' => $row['in'],
                    'out' => $row['out'],
                    'in_2' => $row['in_2'],
                    'out_2' => $row['out_2'],
                    'late' => $row['late'],
                    'device_serial' => $serial,
                ];
            }
        }

        $webhooks->dispatch('attendance.report', $records);
        ActivityLog::record('webhooks', 'report.pushed', sprintf('Pushed the monthly report for %s (%s rows) to %d webhook(s)', $report['month_label'], number_format(count($records)), $subscribed->count()),
            ['period' => $report['period_label'], 'rows' => count($records), 'webhooks' => $subscribed->pluck('name')->all()]);

        return back()->with('success', sprintf(
            'Pushed %s daily report rows (%s) to %d webhook(s).',
            number_format(count($records)),
            $report['month_label'],
            $subscribed->count()
        ));
    }

    /**
     * Prevents spreadsheet formula injection while keeping a standalone "-" intact.
     */
    public static function csvSafe($value): string
    {
        $text = (string) $value;

        return preg_match('/^[=+@]|^-.+/', $text) ? "'".$text : $text;
    }

    /**
     * @return array{0: string, 1: ?string, 2: ?string, 3: ?string, 4: ?string, 5: ?string}
     */
    private function filters(Request $request, array $monthOptions): array
    {
        $defaultMonth = array_key_first($monthOptions) ?? now()->format('Y-m');
        foreach ($monthOptions as $m => $count) {
            if ($count > 0) {
                $defaultMonth = $m;
                break;
            }
        }

        $month = trim((string) $request->input('month', $defaultMonth));
        if (! preg_match('/^\d{4}-\d{2}$/', $month)) {
            $month = $defaultMonth;
        }

        $fromDate = trim((string) $request->input('from_date', ''));
        $toDate = trim((string) $request->input('to_date', ''));
        $fromDate = $fromDate !== '' ? $fromDate : null;
        $toDate = $toDate !== '' ? $toDate : null;

        $userId = trim((string) $request->input('user_id', ''));
        $userId = $userId !== '' ? $userId : null;

        $isFiltered = $request->boolean('filtered');
        $lateAfter = $isFiltered
            ? $request->input('late_after')
            : $request->input('late_after', MonthlyReportBuilder::DEFAULT_LATE_AFTER);
        $earlyOutBefore = $isFiltered
            ? $request->input('early_out_before')
            : $request->input('early_out_before', MonthlyReportBuilder::DEFAULT_EARLY_OUT_BEFORE);

        return [$month, $userId, $lateAfter, $earlyOutBefore, $fromDate, $toDate];
    }
}
