<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adding, naming and deleting employees on this website (never on the terminal).
 * Used by the Employees page and the write API, so both behave and log the same way.
 */
class EmployeeManager
{
    public function __construct(private WebhookDispatcher $webhooks) {}

    /**
     * Adds a person ($adding) or renames one. Names set here win over the terminal's.
     *
     * @return array{status: 'added'|'renamed'|'unchanged', user_id: string, name: string, message: string}
     *
     * @throws ValidationException
     */
    public function save(string $userId, string $name, bool $adding): array
    {
        $userId = trim($userId);
        $name = trim(preg_replace('/\s+/', ' ', mb_scrub($name, 'UTF-8')));
        $prev = DB::table('employees')->where('user_id', $userId)->first();
        $wasDeleted = $prev && $prev->deleted_at !== null;

        if ($adding && $prev && ! $wasDeleted && ($prev->on_device || $prev->name_locked)) {
            throw ValidationException::withMessages(['user_id' => "User ID {$userId} already exists. Rename it instead."]);
        }
        if (! $adding && (! $prev || $wasDeleted) && ! DB::table('attendance_logs')->where('user_id', $userId)->exists()) {
            throw ValidationException::withMessages(['user_id' => "There is no employee #{$userId} to rename."]);
        }

        DB::transaction(function () use ($userId, $name, $prev) {
            $now = now()->format('Y-m-d H:i:s');
            if ($prev) {
                DB::table('employees')->where('user_id', $userId)
                    ->update(['name' => $name, 'name_locked' => true, 'deleted_at' => null, 'updated_at' => $now]);
            } else {
                DB::table('employees')->insert(['user_id' => $userId, 'name' => $name, 'name_locked' => true, 'role' => 0,
                    'card' => '', 'group_name' => '', 'on_device' => false, 'updated_at' => $now]);
            }
            // Reports and exports read the name saved with each punch
            DB::table('attendance_logs')->where('user_id', $userId)->update(['employee_name' => $name]);
        });

        $oldName = trim((string) ($prev->name ?? ''));
        if ($prev && $oldName === $name && ! $wasDeleted) {
            return ['status' => 'unchanged', 'user_id' => $userId, 'name' => $name, 'message' => "No change: {$name} (#{$userId}) already has that name."];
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

        $this->webhooks->dispatchAfterResponse('employee.updated', [[
            'user_id' => $userId,
            'employee_name' => $name,
            'role' => (int) ($prev->role ?? 0),
            'card' => (string) ($prev->card ?? ''),
            'group_name' => (string) ($prev->group_name ?? ''),
            'device_serial' => null,
        ]]);

        return [
            'status' => $adding ? 'added' : 'renamed',
            'user_id' => $userId,
            'name' => $name,
            'message' => $adding ? "Added {$name} (#{$userId})." : "Saved: #{$userId} is now {$name}.",
        ];
    }

    /**
     * Removes an employee from this website. Their punches are kept unless $deletePunches;
     * deleted punches can't come back with a terminal re-send. Null if there is no such person.
     *
     * @return array{user_id: string, name: string, punches: int, punches_deleted: bool, on_terminal: bool, message: string}|null
     */
    public function delete(string $userId, bool $deletePunches): ?array
    {
        $prev = DB::table('employees')->where('user_id', $userId)->first();
        $punchCount = DB::table('attendance_logs')->where('user_id', $userId)->count();
        if ((! $prev && $punchCount === 0) || ($prev && $prev->deleted_at !== null)) {
            return null;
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

        $onTerminal = (bool) ($prev->on_device ?? false);
        ActivityLog::record('employees', 'employee.deleted',
            "Deleted employee {$label}".($deletePunches ? " and their {$punchCount} punches" : ($punchCount ? "; their {$punchCount} punches were kept" : '')),
            ['user_id' => $userId, 'name' => $name, 'on_terminal' => $onTerminal, 'punches' => $punchCount, 'punches_deleted' => $deletePunches],
            subject: "employee:{$userId}");

        return [
            'user_id' => $userId,
            'name' => $name,
            'punches' => $punchCount,
            'punches_deleted' => $deletePunches,
            'on_terminal' => $onTerminal,
            'message' => "Deleted {$label}".($deletePunches ? " and {$punchCount} punches." : ($punchCount ? ". Their {$punchCount} punches are kept." : '.')),
        ];
    }
}
