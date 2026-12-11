<?php

namespace App\Http\Controllers;

use App\Services\ActivityLog;
use App\Services\WebhookDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EmployeeController extends Controller
{
    public function index()
    {
        $punches = DB::table('attendance_logs')
            ->selectRaw('user_id, COUNT(*) AS punches, MAX(punch_time) AS last_punch')
            ->groupBy('user_id')
            ->get()->keyBy('user_id');

        $rows = DB::table('employees')->get()->keyBy('user_id');

        // People with punches but no employee record yet (removed from the terminal before it was synced)
        foreach ($punches as $userId => $p) {
            if (! $rows->has($userId)) {
                $rows->put($userId, (object) ['user_id' => $userId, 'device_uid' => null, 'name' => null, 'name_locked' => false,
                    'role' => 0, 'group_name' => '', 'card' => '', 'on_device' => false, 'deleted_at' => null]);
            }
        }

        $employees = $rows
            // Off the terminal and never punched: nothing to show
            ->filter(fn ($row) => $row->deleted_at === null && ($row->on_device || $punches->has($row->user_id) || $row->name_locked))
            ->map(function ($row) use ($punches) {
                $role = (int) $row->role;
                $name = trim((string) $row->name);

                return [
                    'uid' => $row->device_uid !== null ? (int) $row->device_uid : null,
                    'user_id' => (string) $row->user_id,
                    'name' => $name !== '' ? $name : 'No name on device',
                    'has_name' => $name !== '',
                    'name_set_here' => (bool) $row->name_locked,
                    'on_device' => (bool) $row->on_device,
                    'role' => $role === 14 ? 'Admin' : ($role === 0 ? 'User' : "Role {$role}"),
                    'role_val' => $role,
                    'group' => (string) $row->group_name,
                    'card' => (string) $row->card,
                    'punches' => (int) ($punches[$row->user_id]->punches ?? 0),
                    'last_punch' => isset($punches[$row->user_id]) ? substr($punches[$row->user_id]->last_punch, 0, 10) : null,
                ];
            })
            // On the terminal first (admins, then by name); then the rest, unnamed first so they stand out
            ->sort(fn ($a, $b) => [! $a['on_device'], $b['role_val'], $a['has_name'], strtolower($a['name'])]
                <=> [! $b['on_device'], $a['role_val'], $b['has_name'], strtolower($b['name'])])
            ->values();

        $onDevice = $employees->where('on_device', true);

        return view('employees.index', [
            'employees' => $employees,
            'onDeviceCount' => $onDevice->count(),
            'adminCount' => $onDevice->where('role', 'Admin')->count(),
            'offDeviceCount' => $employees->where('on_device', false)->count(),
            'unnamedCount' => $employees->where('has_name', false)->count(),
        ]);
    }

    /** Adds an employee, or renames one. The name is kept even when the terminal reports another. */
    public function save(Request $request, WebhookDispatcher $webhooks)
    {
        $data = $request->validateWithBag('employee', [
            'user_id' => ['required', 'string', 'max:24', 'regex:/^[0-9A-Za-z_-]+$/'],
            'name' => ['required', 'string', 'max:100'],
            'original_user_id' => ['nullable', 'string'],
        ], [
            'user_id.regex' => 'The user ID can only contain letters, numbers, "-" and "_", as on the terminal.',
        ], ['user_id' => 'user ID']);

        $userId = trim($data['user_id']);
        $name = trim(preg_replace('/\s+/', ' ', mb_scrub($data['name'], 'UTF-8')));
        $prev = DB::table('employees')->where('user_id', $userId)->first();
        $adding = ($data['original_user_id'] ?? '') === '';

        $wasDeleted = $prev && $prev->deleted_at !== null;
        if ($adding && $prev && ! $wasDeleted && ($prev->on_device || $prev->name_locked)) {
            return back()->withErrors(['user_id' => "User ID {$userId} already exists. Use Edit on that row to rename it."], 'employee')->withInput();
        }
        if (! $adding && $data['original_user_id'] !== $userId) {
            return back()->withErrors(['user_id' => 'The user ID of an existing employee can’t be changed.'], 'employee')->withInput();
        }

        DB::transaction(function () use ($userId, $name, $prev) {
            if ($prev) {
                DB::table('employees')->where('user_id', $userId)
                    ->update(['name' => $name, 'name_locked' => true, 'deleted_at' => null, 'updated_at' => now()->format('Y-m-d H:i:s')]);
            } else {
                DB::table('employees')->insert(['user_id' => $userId, 'name' => $name, 'name_locked' => true, 'role' => 0,
                    'card' => '', 'group_name' => '', 'on_device' => false, 'updated_at' => now()->format('Y-m-d H:i:s')]);
            }
            // Reports and exports read the name saved with each punch
            DB::table('attendance_logs')->where('user_id', $userId)->update(['employee_name' => $name]);
        });

        $oldName = trim((string) ($prev->name ?? ''));
        if ($prev && $oldName === $name && ! $wasDeleted) {
            return back()->with('success', "No change: {$name} (#{$userId}) already has that name.");
        }

        if ($adding) {
            [$action, $text] = ['employee.added', "Added employee {$name} (#{$userId})"];
        } elseif ($oldName === '') {
            [$action, $text] = ['employee.renamed', "Named employee #{$userId}: {$name}"];
        } else {
            [$action, $text] = ['employee.renamed', "Renamed employee #{$userId} from {$oldName} to {$name}"];
        }
        ActivityLog::record('employees', $action, $text,
            ['user_id' => $userId] + ActivityLog::changes(['name' => $oldName], ['name' => $name]), subject: "employee:{$userId}");

        $webhooks->dispatchAfterResponse('employee.updated', [[
            'user_id' => $userId,
            'employee_name' => $name,
            'role' => (int) ($prev->role ?? 0),
            'card' => (string) ($prev->card ?? ''),
            'group_name' => (string) ($prev->group_name ?? ''),
            'device_serial' => null,
        ]]);

        return back()->with('success', $adding ? "Added {$name} (#{$userId})." : "Saved: #{$userId} is now {$name}.");
    }

    /**
     * Removes an employee from this website (not from the terminal). Their punches are kept
     * unless the admin ticks the box; deleted punches can't come back with a terminal re-send.
     */
    public function destroy(Request $request)
    {
        $data = $request->validate([
            'user_id' => ['required', 'string', 'max:24'],
            'delete_punches' => ['nullable', 'boolean'],
        ]);
        $userId = $data['user_id'];
        $deletePunches = (bool) ($data['delete_punches'] ?? false);

        $prev = DB::table('employees')->where('user_id', $userId)->first();
        $punchCount = DB::table('attendance_logs')->where('user_id', $userId)->count();
        if ((! $prev && $punchCount === 0) || ($prev && $prev->deleted_at !== null)) {
            return back()->with('error', "There is no employee #{$userId} to delete.");
        }
        $name = trim((string) ($prev->name ?? '')) ?: (string) DB::table('attendance_logs')->where('user_id', $userId)->whereNotNull('employee_name')->value('employee_name');
        $label = $name !== '' ? "{$name} (#{$userId})" : "#{$userId}";

        DB::transaction(function () use ($userId, $prev, $deletePunches) {
            $now = now()->format('Y-m-d H:i:s');
            if ($prev) {
                DB::table('employees')->where('user_id', $userId)->update(['deleted_at' => $now, 'updated_at' => $now]);
            } else {
                DB::table('employees')->insert(['user_id' => $userId, 'role' => 0, 'card' => '', 'group_name' => '',
                    'on_device' => false, 'deleted_at' => $now, 'updated_at' => $now]);
            }
            if ($deletePunches) {
                // Remember them so a re-send from the terminal doesn't bring them back
                DB::table('attendance_logs')->where('user_id', $userId)->orderBy('id')
                    ->chunkById(1000, function ($rows) use ($now) {
                        DB::table('suppressed_punches')->insertOrIgnore($rows->map(fn ($r) => [
                            'user_id' => $r->user_id, 'punch_time' => $r->punch_time, 'created_at' => $now,
                        ])->all());
                    });
                DB::table('attendance_logs')->where('user_id', $userId)->delete();
            }
        });

        ActivityLog::record('employees', 'employee.deleted',
            "Deleted employee {$label}".($deletePunches ? " and their {$punchCount} punches" : ($punchCount ? "; their {$punchCount} punches were kept" : '')),
            ['user_id' => $userId, 'name' => $name, 'on_terminal' => (bool) ($prev->on_device ?? false),
                'punches' => $punchCount, 'punches_deleted' => $deletePunches],
            subject: "employee:{$userId}");

        return back()->with('success', "Deleted {$label}"
            .($deletePunches ? " and {$punchCount} punches." : ($punchCount ? ". Their {$punchCount} punches are kept." : '.')));
    }
}
