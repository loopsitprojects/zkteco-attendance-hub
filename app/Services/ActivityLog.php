<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The system's activity log: who did what, and when. Recording never interrupts
 * the action being recorded; a failure to write is only reported to the error log.
 */
class ActivityLog
{
    public const CATEGORIES = [
        'auth' => 'Sign-in',
        'attendance' => 'Attendance',
        'device' => 'Terminal',
        'settings' => 'Settings',
        'employees' => 'Employees',
        'users' => 'Logins',
        'webhooks' => 'Webhooks & API',
        'export' => 'Exports',
    ];

    /**
     * @param  string  $category  One of CATEGORIES
     * @param  string  $action  Short machine name, e.g. "attendance.edited"
     * @param  array<string, mixed>  $properties  Details shown when the entry is expanded
     * @param  User|null|false  $user  Who did it; null = the signed-in user, false = the system
     */
    public static function record(
        string $category,
        string $action,
        string $description,
        array $properties = [],
        ?string $subject = null,
        User|null|false $user = null,
    ): void {
        try {
            if ($user === null) {
                $user = auth()->user();
            }
            // Changes made through the API are credited to the token that made them
            $apiToken = $user ? null : request()->attributes->get('api_token');
            $actor = $user ? $user->name : ($apiToken ? "API: {$apiToken->name}" : null);

            DB::table('activity_logs')->insert([
                'user_id' => $user ? $user->id : null,
                'user_name' => $actor !== null ? mb_substr($actor, 0, 100) : null,
                'category' => $category,
                'action' => mb_substr($action, 0, 50),
                'description' => mb_substr($description, 0, 500),
                'subject' => $subject !== null ? mb_substr($subject, 0, 100) : null,
                'properties' => $properties ? json_encode($properties, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : null,
                'ip' => app()->runningInConsole() && ! app()->runningUnitTests() ? null : request()->ip(),   // none for scheduled tasks and commands
                'created_at' => now()->format('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::error('Could not write to the activity log', ['action' => $action, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Before/after values that differ, for an "updated" entry.
     *
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public static function changes(array $before, array $after): array
    {
        $changes = [];
        foreach ($after as $key => $value) {
            if (($before[$key] ?? null) != $value) {
                $changes[$key] = ['from' => $before[$key] ?? null, 'to' => $value];
            }
        }

        return $changes;
    }
}
