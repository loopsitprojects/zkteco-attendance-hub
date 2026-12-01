<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Webhook extends Model
{
    public const EVENTS = [
        'punch.received' => 'Real-time punch received (ADMS push / live listener)',
        'attendance.synced' => 'New punches from device sync',
        'employee.updated' => 'Employee enrolled or updated',
    ];

    public const FIELDS = [
        'user_id' => 'User ID',
        'employee_name' => 'Employee Name',
        'punch_state' => 'Punch State (Check In / Out)',
        'punch_time' => 'Punch Timestamp',
        'verify_type' => 'Verification Method',
        'source' => 'Source (push / live / device)',
        'device_serial' => 'Terminal Serial Number',
        'raw_status' => 'Raw Verify Code',
        'raw_punch' => 'Raw State Code',
        'role' => 'Terminal Role (employee event)',
        'card' => 'Card Number (employee event)',
        'group_name' => 'Department / Group (employee event)',
    ];

    public const DEFAULT_FIELDS = [
        'user_id',
        'employee_name',
        'punch_state',
        'punch_time',
        'verify_type',
        'source',
        'device_serial',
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
