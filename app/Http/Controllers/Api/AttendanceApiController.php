<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MonthlyReportBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AttendanceApiController extends Controller
{
    /** GET /api/employees — returns enrolled/known employees for pull sync. */
    public function employees(Request $request)
    {
        $perPage = max(1, min(500, (int) $request->query('per_page', 100)));
        $page = max(1, (int) $request->query('page', 1));

        $query = DB::table('employees')->select([
            'user_id',
            'device_uid',
            'name',
            'role',
            'card',
            'group_name',
            'on_device',
            'updated_at',
        ]);

        if ($request->has('on_device')) {
            $query->where('on_device', $request->boolean('on_device'));
        }

        if ($updatedSince = $this->normalizeTimestamp($request->query('updated_since'))) {
            $query->where('updated_at', '>=', $updatedSince);
        }

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('user_id', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%");
            });
        }

        $paginator = $query->orderBy('user_id')->paginate($perPage, ['*'], 'page', $page);

        $rows = array_map(fn ($r) => [
            'user_id' => (string) $r->user_id,
            'device_uid' => $r->device_uid !== null ? (int) $r->device_uid : null,
            'name' => (string) ($r->name ?? ''),
            'role' => (int) $r->role,
            'card' => (string) ($r->card ?? ''),
            'group_name' => (string) ($r->group_name ?? ''),
            'on_device' => (bool) $r->on_device,
            'updated_at' => $r->updated_at,
        ], $paginator->items());

        return response()->json([
            'data' => $rows,
            'meta' => [
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    /** GET /api/attendance — returns raw punches with date, user, or cursor (since_id) filters. */
    public function attendance(Request $request)
    {
        $perPage = max(1, min(1000, (int) $request->query('per_page', 200)));
        $page = max(1, (int) $request->query('page', 1));

        $query = DB::table('attendance_logs as a')
            ->leftJoin('employees as e', 'e.user_id', '=', 'a.user_id')
            ->selectRaw("a.id, a.user_id, COALESCE(NULLIF(e.name, ''), a.employee_name) AS employee_name, a.punch_state, a.verify_type, a.raw_status, a.raw_punch, a.punch_time, a.source, a.created_at");

        if ($userId = trim((string) $request->query('user_id', ''))) {
            $query->where('a.user_id', $userId);
        }

        if ($from = $this->normalizeTimestamp($request->query('from'), false)) {
            $query->where('a.punch_time', '>=', $from);
        }

        if ($to = $this->normalizeTimestamp($request->query('to'), true)) {
            $query->where('a.punch_time', '<=', $to);
        }

        if ($updatedSince = $this->normalizeTimestamp($request->query('updated_since'), false)) {
            $query->where('a.created_at', '>=', $updatedSince);
        }

        if ($request->filled('since_id')) {
            $query->where('a.id', '>', max(0, (int) $request->query('since_id')));
            $query->orderBy('a.id');
        } elseif (strtolower((string) $request->query('sort', 'asc')) === 'desc') {
            $query->orderByDesc('a.punch_time')->orderByDesc('a.id');
        } else {
            $query->orderBy('a.punch_time')->orderBy('a.id');
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $items = $paginator->items();

        $maxId = null;
        $rows = [];
        foreach ($items as $r) {
            $id = (int) $r->id;
            $maxId = $maxId === null ? $id : max($maxId, $id);
            $rows[] = [
                'id' => $id,
                'user_id' => (string) $r->user_id,
                'employee_name' => (string) ($r->employee_name ?? ''),
                'punch_state' => (string) $r->punch_state,
                'verify_type' => (string) ($r->verify_type ?? 'Unknown'),
                'raw_status' => $r->raw_status !== null ? (int) $r->raw_status : null,
                'raw_punch' => $r->raw_punch !== null ? (int) $r->raw_punch : null,
                'punch_time' => (string) $r->punch_time,
                'source' => (string) $r->source,
                'created_at' => $r->created_at,
            ];
        }

        return response()->json([
            'data' => $rows,
            'meta' => [
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'max_id' => $maxId,
            ],
        ]);
    }

    /** GET /api/attendance/summary — returns the summarized daily report per employee for a month. */
    public function summary(Request $request, MonthlyReportBuilder $builder)
    {
        $month = trim((string) $request->query('month', now()->format('Y-m')));
        if (! preg_match('/^\d{4}-\d{2}$/', $month)) {
            $month = now()->format('Y-m');
        }

        $userId = trim((string) $request->query('user_id', ''));
        $userId = $userId !== '' ? $userId : null;

        $lateAfter = $request->has('late_after')
            ? $request->query('late_after')
            : MonthlyReportBuilder::DEFAULT_LATE_AFTER;
        $earlyOutBefore = $request->has('early_out_before')
            ? $request->query('early_out_before')
            : MonthlyReportBuilder::DEFAULT_EARLY_OUT_BEFORE;

        $perPage = max(1, min(100, (int) $request->query('per_page', 50)));
        $page = max(1, (int) $request->query('page', 1));
        $fromDate = $request->query('from', $request->query('from_date'));
        $toDate = $request->query('to', $request->query('to_date'));

        $report = $builder->build($month, $userId, $lateAfter, $earlyOutBefore, $page, $perPage, $fromDate, $toDate);

        $data = array_map(fn ($emp) => [
            'user_id' => $emp['user_id'],
            'employee_name' => $emp['name'],
            'present_days' => $emp['present_days'],
            'absent_days' => $emp['absent_days'],
            'total_late' => $emp['total_late'],
            'days' => array_map(fn ($d) => [
                'date' => $d['date'],
                'day' => $d['day'],
                'pr_ab' => $d['pr_ab'],
                'in' => $d['in'],
                'out' => $d['out'],
                'in_2' => $d['in_2'],
                'out_2' => $d['out_2'],
                'late' => $d['late'],
            ], $emp['rows']),
        ], $report['employees']);

        return response()->json([
            'month' => $report['month'],
            'period' => $report['period_label'],
            'data' => $data,
            'meta' => $report['pagination'],
        ]);
    }

    private function normalizeTimestamp(?string $value, bool $endOfDay = false): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
            return $trimmed.($endOfDay ? ' 23:59:59' : ' 00:00:00');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}$/', $trimmed)) {
            return str_replace('T', ' ', $trimmed);
        }

        return null;
    }
}
