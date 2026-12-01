<?php

namespace App\Http\Controllers;

use App\Models\Webhook;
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

        [$month, $userId, $lateAfter, $earlyOutBefore] = $this->filters($request, $monthOptions);
        $perPage = (int) $request->query('per_page', 1);
        if (! in_array($perPage, [1, 5, 10, 25], true)) {
            $perPage = 1;
        }
        $page = max(1, (int) $request->query('page', 1));

        $report = $builder->build($month, $userId, $lateAfter, $earlyOutBefore, $page, $perPage);
        $reportWebhookCount = Webhook::where('active', true)->get()
            ->filter(fn (Webhook $w) => $w->subscribesTo('attendance.report'))
            ->count();

        return view('reports.index', [
            'employeeOptions' => $employeeOptions,
            'monthOptions' => $monthOptions,
            'selectedMonth' => $report['month'],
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
        [$month, $userId, $lateAfter, $earlyOutBefore] = $this->filters($request, $monthOptions);
        $report = $builder->build($month, $userId, $lateAfter, $earlyOutBefore);

        $path = $xlsx->createMonthlyReport($report);

        $slug = $userId !== null && isset($report['employees'][0])
            ? preg_replace('/[^0-9A-Za-z_-]+/', '_', $report['employees'][0]['name'] ?: $userId)
            : 'all_employees';
        $filename = "summarized_attendance_{$report['month']}_{$slug}.xlsx";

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
        [$month, $userId, $lateAfter, $earlyOutBefore] = $this->filters($request, $monthOptions);
        $report = $builder->build($month, $userId, $lateAfter, $earlyOutBefore);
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

        return back()->with('success', sprintf(
            'Pushed %s daily report rows (%s) to %d webhook(s).',
            number_format(count($records)),
            $report['month_label'],
            $subscribed->count()
        ));
    }

    /**
     * @return array{0: string, 1: ?string, 2: ?string, 3: ?string}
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

        $userId = trim((string) $request->input('user_id', ''));
        $userId = $userId !== '' ? $userId : null;

        $isFiltered = $request->boolean('filtered');
        $lateAfter = $isFiltered
            ? $request->input('late_after')
            : $request->input('late_after', MonthlyReportBuilder::DEFAULT_LATE_AFTER);
        $earlyOutBefore = $isFiltered
            ? $request->input('early_out_before')
            : $request->input('early_out_before', MonthlyReportBuilder::DEFAULT_EARLY_OUT_BEFORE);

        return [$month, $userId, $lateAfter, $earlyOutBefore];
    }
}
