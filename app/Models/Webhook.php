<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Webhook extends Model
{
    public const EVENTS = [
        'punch.received' => 'Real-time punch received (ADMS push / live listener)',
        'attendance.synced' => 'New punches from device sync',
        'attendance.report' => 'Monthly summarized report pushed from Reports',
        'employee.updated' => 'Employee enrolled or updated',
        'attendance.edited' => 'In / Out times corrected by an administrator (sends the corrected day)',
    ];

    public const DAILY_SUMMARY_FIELDS = [
        'date',
        'day',
        'pr_ab',
        'in',
        'out',
        'in_2',
        'out_2',
        'late',
    ];

    public const RAW_PUNCH_FIELDS = [
        'punch_state',
        'punch_time',
        'raw_status',
        'raw_punch',
    ];

    public const FIELDS = [
        'user_id' => 'Employee Number',
        'employee_name' => 'Employee Name',
        'date' => 'Date (dd/mm/yyyy)',
        'day' => 'Day (Working Day / Saturday / Sunday)',
        'pr_ab' => 'Pr/Ab (Pr / Ab / -)',
        'in' => 'In (HH:MM)',
        'out' => 'Out (HH:MM)',
        'in_2' => 'In 2 (HH:MM)',
        'out_2' => 'Out 2 (HH:MM)',
        'late' => 'Late (HH:MM)',
        'punch_state' => 'Raw Punch State (Check In / Out)',
        'punch_time' => 'Raw Punch Timestamp',
        'verify_type' => 'Verification Method',
        'source' => 'Source (push / live / device)',
        'device_serial' => 'Terminal Serial Number',
        'raw_status' => 'Raw Verify Code',
        'raw_punch' => 'Raw State Code',
        'role' => 'Terminal Role (employee event)',
        'card' => 'Card Number (employee event)',
        'group_name' => 'Department / Group (employee event)',
        'punch_times' => 'All punch times for the day after the edit (edit event)',
        'previous' => 'In / Out / In 2 / Out 2 before the edit (edit event)',
        'reason' => 'Reason for the edit (edit event)',
        'edited_by' => 'Administrator who made the edit (edit event)',
    ];

    public const DEFAULT_FIELDS = [
        'user_id',
        'employee_name',
        'date',
        'day',
        'pr_ab',
        'in',
        'out',
        'in_2',
        'out_2',
        'late',
    ];

    protected $fillable = [
        'name',
        'url',
        'secret',
        'events',
        'fields',
        'active',
        'last_triggered_at',
        'last_status_code',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'events' => 'array',
            'fields' => 'array',
            'active' => 'boolean',
            'last_triggered_at' => 'datetime',
        ];
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class)->latest('id');
    }

    public function subscribesTo(string $event): bool
    {
        return $this->active && in_array($event, $this->events ?? [], true);
    }

    public function requestsDailySummary(): bool
    {
        return array_intersect($this->fields ?? [], self::DAILY_SUMMARY_FIELDS) !== [];
    }

    public function requestsRawPunchFields(): bool
    {
        return array_intersect($this->fields ?? [], self::RAW_PUNCH_FIELDS) !== [];
    }

    /** Filters a record array so only the fields selected for this webhook are included. */
    public function filterRecord(array $record): array
    {
        $allowed = array_flip($this->fields ?? []);
        $filtered = [];
        foreach (array_keys(self::FIELDS) as $field) {
            if (isset($allowed[$field]) && array_key_exists($field, $record)) {
                $filtered[$field] = $record[$field];
            }
        }

        return $filtered;
    }
}
