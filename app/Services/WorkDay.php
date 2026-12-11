<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * When a working day begins. With "Day starts at" 04:00, a punch at 02:30 on 2 Dec
 * belongs to 1 Dec, so a shift that runs past midnight stays on one report row.
 * The default, 00:00, is the plain calendar day.
 */
class WorkDay
{
    public const SETTING = 'day_starts_at';

    public const DEFAULT = '00:00';

    /** Latest allowed start: later than this would swallow normal morning arrivals. */
    public const LATEST = '12:00';

    private static ?string $start = null;

    /** The app instance the cached value was read in, so each test (and each queue job) reads afresh. */
    private static ?int $appId = null;

    /** "HH:MM" the working day begins. */
    public static function start(): string
    {
        if (self::$appId !== spl_object_id(app())) {
            self::$start = null;
            self::$appId = spl_object_id(app());
        }
        if (self::$start === null) {
            $value = (string) (DB::table('settings')->where('key', self::SETTING)->value('value') ?? '');
            self::$start = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) && $value <= self::LATEST ? $value : self::DEFAULT;
        }

        return self::$start;
    }

    public static function save(string $hhmm): void
    {
        DB::table('settings')->upsert([['key' => self::SETTING, 'value' => $hhmm]], ['key'], ['value']);
        self::$start = null;
    }

    /** Forgets the cached value (tests, and after saving). */
    public static function flush(): void
    {
        self::$start = null;
    }

    /** Minutes after midnight that the day begins. */
    public static function offset(): int
    {
        [$h, $m] = array_map('intval', explode(':', self::start()));

        return $h * 60 + $m;
    }

    /**
     * First and last moment of a working day, as "Y-m-d H:i:s".
     *
     * @return array{0: string, 1: string}
     */
    public static function bounds(string $date): array
    {
        $from = Carbon::createFromFormat('Y-m-d H:i', $date.' '.self::start())->startOfMinute();

        return [$from->format('Y-m-d H:i:s'), $from->copy()->addDay()->subSecond()->format('Y-m-d H:i:s')];
    }

    /** The working day a "Y-m-d H:i:s" punch belongs to. */
    public static function dateOf(string $timestamp): string
    {
        if (self::offset() === 0) {
            return substr($timestamp, 0, 10);
        }

        return Carbon::parse($timestamp)->subMinutes(self::offset())->format('Y-m-d');
    }

    /** Today's working day (before the start time it is still yesterday's). */
    public static function today(): Carbon
    {
        return Carbon::parse(self::dateOf(now()->format('Y-m-d H:i:s')))->startOfDay();
    }

    /**
     * Minutes from the working day's midnight. A punch after midnight counts
     * past 1440, so 02:30 the next morning is 1590 and sorts after 22:00.
     */
    public static function minutes(string $date, string $timestamp): int
    {
        $base = Carbon::createFromFormat('Y-m-d', $date)->startOfDay();

        return (int) round($base->diffInMinutes(Carbon::parse($timestamp), false));
    }

    /** "Y-m-d H:i:00" for a typed "HH:MM" on a working day: times before the start fall on the next date. */
    public static function timestamp(string $date, string $hhmm): string
    {
        $day = Carbon::createFromFormat('Y-m-d', $date)->startOfDay();
        if ($hhmm < self::start()) {
            $day->addDay();
        }

        return $day->format('Y-m-d').' '.$hhmm.':00';
    }

    /** Orders "HH:MM" values within a working day (02:00 after 22:00 when the day starts at 04:00). */
    public static function sortKey(string $hhmm): string
    {
        return ($hhmm < self::start() ? '1' : '0').$hhmm;
    }
}
