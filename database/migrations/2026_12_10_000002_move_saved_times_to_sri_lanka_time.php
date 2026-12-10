<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The app now always runs on Sri Lanka time (config/app.php). Times the server saved
 * before that used APP_TIMEZONE from .env, or UTC when it was missing, so they are
 * moved by the difference once. Punch times come from the terminal's own clock and
 * are not touched.
 */
return new class extends Migration
{
    /** Date-time columns the server filled in itself. */
    private const COLUMNS = [
        'activity_logs' => ['created_at'],
        'attendance_logs' => ['created_at'],
        'webhook_deliveries' => ['created_at'],
        'webhooks' => ['last_triggered_at'],
        'api_tokens' => ['last_used_at'],
    ];

    public function up(): void
    {
        $minutes = $this->minutesBehindSriLanka();
        if ($minutes === 0) {
            return;
        }

        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                DB::table($table)->whereNotNull($column)
                    ->update([$column => DB::raw("DATE_ADD(`{$column}`, INTERVAL {$minutes} MINUTE)")]);
            }
        }
    }

    public function down(): void
    {
        // The previous time zone isn't recorded, so the shift can't be reversed safely.
    }

    /** How far the time zone the server used before was behind Sri Lanka time. */
    private function minutesBehindSriLanka(): int
    {
        // Read .env itself: when the config is cached, env() returns nothing.
        $previous = 'UTC';
        $envFile = base_path('.env');
        if (is_readable($envFile) && preg_match('/^APP_TIMEZONE\s*=\s*"?([A-Za-z0-9_\/+\-]+)"?\s*$/m', (string) file_get_contents($envFile), $m)) {
            $previous = $m[1];
        }

        try {
            $now = new DateTimeImmutable('now');
            $colombo = (new DateTimeZone('Asia/Colombo'))->getOffset($now);
            $old = (new DateTimeZone($previous))->getOffset($now);
        } catch (Throwable) {
            return 0;   // unknown zone name: leave the times alone
        }

        return intdiv($colombo - $old, 60);
    }
};
