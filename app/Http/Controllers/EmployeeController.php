<?php

namespace App\Http\Controllers;

use App\Services\EmployeeManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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
    public function save(Request $request, EmployeeManager $employees)
    {
        $data = $request->validateWithBag('employee', [
            'user_id' => ['required', 'string', 'max:24', 'regex:/^[0-9A-Za-z_-]+$/'],
            'name' => ['required', 'string', 'max:100'],
            'original_user_id' => ['nullable', 'string'],
        ], [
            'user_id.regex' => 'The user ID can only contain letters, numbers, "-" and "_", as on the terminal.',
        ], ['user_id' => 'user ID']);

        $adding = ($data['original_user_id'] ?? '') === '';
        if (! $adding && $data['original_user_id'] !== trim($data['user_id'])) {
            return back()->withErrors(['user_id' => 'The user ID of an existing employee can’t be changed.'], 'employee')->withInput();
        }

        try {
            $result = $employees->save($data['user_id'], $data['name'], $adding);
        } catch (ValidationException $e) {
            throw $e->errorBag('employee');
        }

        return back()->with('success', $result['message']);
    }

    /**
     * Removes an employee from this website (not from the terminal). Their punches are kept
     * unless the admin ticks the box; deleted punches can't come back with a terminal re-send.
     */
    public function destroy(Request $request, EmployeeManager $employees)
    {
        $data = $request->validate([
            'user_id' => ['required', 'string', 'max:24'],
            'delete_punches' => ['nullable', 'boolean'],
        ]);

        $result = $employees->delete($data['user_id'], (bool) ($data['delete_punches'] ?? false));
        if ($result === null) {
            return back()->with('error', "There is no employee #{$data['user_id']} to delete.");
        }

        return back()->with('success', $result['message']);
    }
}
