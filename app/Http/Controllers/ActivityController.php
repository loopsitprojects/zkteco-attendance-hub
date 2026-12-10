<?php

namespace App\Http\Controllers;

use App\Services\ActivityLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The activity log: everything people and the terminal did in the system (administrators only). */
class ActivityController extends Controller
{
    public function index(Request $request)
    {
        $filters = $this->filters($request);
        $entries = $this->query($filters)->paginate(50)->withQueryString();

        $users = DB::table('activity_logs')->whereNotNull('user_name')
            ->selectRaw('user_id, MAX(user_name) AS user_name')->groupBy('user_id')
            ->orderBy('user_name')->pluck('user_name', 'user_id')->all();

        return view('activity.index', [
            'entries' => $entries,
            'filters' => $filters,
            'categories' => ActivityLog::CATEGORIES,
            'users' => $users,
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = $this->filters($request);
        ActivityLog::record('export', 'activity.exported', 'Exported the activity log as CSV', array_filter($filters));

        return response()->streamDownload(function () use ($filters) {
            $fp = fopen('php://output', 'w');
            fwrite($fp, "\xEF\xBB\xBF");
            fputcsv($fp, ['Time', 'Who', 'Category', 'Action', 'Description', 'Details', 'IP address']);
            foreach ($this->query($filters)->cursor() as $row) {
                fputcsv($fp, array_map([AttendanceController::class, 'csvSafe'], [
                    $row->created_at,
                    $row->user_name ?? ($row->user_id ? 'Deleted login' : 'System'),
                    ActivityLog::CATEGORIES[$row->category] ?? $row->category,
                    $row->action,
                    $row->description,
                    (string) $row->properties,
                    $row->ip,
                ]));
            }
            fclose($fp);
        }, 'activity_log_'.now()->format('Ymd_His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function filters(Request $request): array
    {
        $date = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';

        return [
            'q' => trim((string) $request->query('q', '')),
            'category' => array_key_exists((string) $request->query('category'), ActivityLog::CATEGORIES) ? (string) $request->query('category') : '',
            'user' => (string) $request->query('user', ''),
            'from' => $date($request->query('from')),
            'to' => $date($request->query('to')),
        ];
    }

    private function query(array $f)
    {
        $query = DB::table('activity_logs')->orderByDesc('created_at')->orderByDesc('id');

        if ($f['category'] !== '') {
            $query->where('category', $f['category']);
        }
        if ($f['user'] === 'system') {
            $query->whereNull('user_id');
        } elseif ($f['user'] !== '' && ctype_digit($f['user'])) {
            $query->where('user_id', (int) $f['user']);
        }
        if ($f['from'] !== '') {
            $query->where('created_at', '>=', "{$f['from']} 00:00:00");
        }
        if ($f['to'] !== '') {
            $query->where('created_at', '<=', "{$f['to']} 23:59:59");
        }
        if ($f['q'] !== '') {
            $like = '%'.addcslashes($f['q'], '%_\\').'%';
            $query->where(fn ($q) => $q->where('description', 'like', $like)
                ->orWhere('user_name', 'like', $like)
                ->orWhere('action', 'like', $like)
                ->orWhere('ip', 'like', $like));
        }

        return $query;
    }
}
