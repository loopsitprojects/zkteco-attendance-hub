<?php

namespace App\Services;

use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Dispatches filtered attendance and employee payloads to configured HTTP webhooks.
 */
class WebhookDispatcher
{
    private const MAX_DELIVERIES_PER_WEBHOOK = 25;

    /** @var list<array{0: string, 1: list<array<string, mixed>>}> */
    private array $pending = [];

    private bool $terminatingRegistered = false;

    public function __construct(private MonthlyReportBuilder $reports) {}

    /**
     * Queues delivery to run after the current HTTP response finishes (so the ZKTeco
     * terminal never times out waiting on a slow downstream webhook server).
     *
     * @param  list<array<string, mixed>>  $records
     */
    public function dispatchAfterResponse(string $event, array $records): void
    {
        if ($records === []) {
            return;
        }

        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            $this->dispatch($event, $records);

            return;
        }

        $this->pending[] = [$event, $records];

        if (! $this->terminatingRegistered) {
            $this->terminatingRegistered = true;
            app()->terminating(function () {
                $batches = $this->pending;
                $this->pending = [];
                foreach ($batches as [$ev, $recs]) {
                    $this->dispatch($ev, $recs);
                }
            });
        }
    }

    /**
     * Immediately sends the event payload to every active webhook subscribed to it.
     *
     * @param  list<array<string, mixed>>  $records
     */
    public function dispatch(string $event, array $records): void
    {
        if ($records === []) {
            return;
        }

        $webhooks = Webhook::where('active', true)->get();
        $matching = $webhooks->filter(fn (Webhook $w) => $w->subscribesTo($event));
        if ($matching->isEmpty()) {
            return;
        }

        if (in_array($event, ['punch.received', 'attendance.synced'], true)
            && $matching->contains(fn (Webhook $w) => $w->requestsDailySummary())) {
            $records = $this->enrichDailySummary($records);
        }

        foreach ($matching as $webhook) {
            $this->deliver($webhook, $event, $records);
        }
    }

    /** Sends a sample test payload to verify connectivity and selected fields. */
    public function sendTest(Webhook $webhook, ?string $deviceSerial = null): WebhookDelivery
    {
        $event = ($webhook->events ?? [])[0] ?? 'punch.received';
        $editFields = $event === 'attendance.edited' ? [
            'source' => 'manual',
            'punch_times' => ['09:30', '16:53'],
            'previous' => ['in' => '09:45', 'out' => '16:53', 'in_2' => '', 'out_2' => ''],
            'reason' => 'Test: forgot to punch in',
            'edited_by' => 'Test Administrator',
        ] : [];
        $sample = $event === 'employee.updated'
            ? [[
                'user_id' => '000207',
                'employee_name' => 'Kavindi Witharana',
                'role' => 0,
                'card' => '12345678',
                'group_name' => '1',
                'device_serial' => $deviceSerial ?: 'TEST_SERIAL',
            ]]
            : [[
                'user_id' => '000207',
                'employee_name' => 'Kavindi Witharana',
                'date' => '01/10/2026',
                'day' => 'Working Day',
                'pr_ab' => 'Pr',
                'in' => '09:30',
                'out' => '16:53',
                'in_2' => '00:00',
                'out_2' => '00:00',
                'late' => '00:07',
                'punch_state' => 'CHECK IN',
                'punch_time' => '2026-10-01 09:30:00',
                'verify_type' => 'Fingerprint',
                'raw_status' => 1,
                'raw_punch' => 0,
                'source' => 'test',
                'device_serial' => $deviceSerial ?: 'TEST_SERIAL',
            ]];
        if ($editFields) {
            $sample[0] = $editFields + $sample[0];
            unset($sample[0]['punch_state'], $sample[0]['punch_time'], $sample[0]['raw_status'], $sample[0]['raw_punch'], $sample[0]['verify_type']);
        }

        return $this->deliver($webhook, $event, $sample);
    }

    /**
     * Merges daily summarized attendance columns (Date, Day, Pr/Ab, In, Out, In 2, Out 2, Late)
     * onto punch records using the saved punches for each affected (user_id, date).
     *
     * @param  list<array<string, mixed>>  $records
     * @return list<array<string, mixed>>
     */
    private function enrichDailySummary(array $records): array
    {
        $cache = [];
        $enriched = [];
        foreach ($records as $record) {
            $userId = (string) ($record['user_id'] ?? '');
            $punchTime = (string) ($record['punch_time'] ?? '');
            $isoDate = preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/', $punchTime) ? WorkDay::dateOf($punchTime) : '';
            if ($userId !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $isoDate)) {
                $key = "{$userId}|{$isoDate}";
                $cache[$key] ??= $this->reports->summarizeUserDay(
                    $userId,
                    $record['employee_name'] ?? null,
                    $isoDate,
                );
                // Keep punch-level fields while supplying computed daily summary columns
                $enriched[] = array_merge($record, $cache[$key]);
            } else {
                $enriched[] = $record;
            }
        }

        return $enriched;
    }

    private function deliver(Webhook $webhook, string $event, array $records): WebhookDelivery
    {
        if (in_array($event, ['punch.received', 'attendance.synced'], true)
            && $webhook->requestsDailySummary()
            && ! $webhook->requestsRawPunchFields()) {
            $deduped = [];
            foreach ($records as $r) {
                $deduped[($r['user_id'] ?? '').'|'.($r['date'] ?? '')] = $r;
            }
            $records = array_values($deduped);
        }

        $filtered = array_values(array_map(fn ($r) => $webhook->filterRecord($r), $records));
        $body = json_encode([
            'event' => $event,
            'webhook_id' => $webhook->id,
            'sent_at' => now()->toIso8601String(),
            'count' => count($filtered),
            'data' => $filtered,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $headers = [
            'Content-Type' => 'application/json',
            'User-Agent' => 'AttendanceHub-Webhook/1.0',
            'X-Webhook-Event' => $event,
            'X-Webhook-Id' => (string) $webhook->id,
            'X-Webhook-Delivery' => (string) Str::uuid(),
        ];
        if ((string) $webhook->secret !== '') {
            $headers['X-Webhook-Signature'] = 'sha256='.hash_hmac('sha256', (string) $body, (string) $webhook->secret);
        }

        $t0 = microtime(true);
        $statusCode = null;
        $success = false;
        $responseBody = null;
        $error = null;

        try {
            $response = Http::connectTimeout(3)
                ->timeout(5)
                ->withHeaders($headers)
                ->withBody((string) $body, 'application/json')
                ->post($webhook->url);

            $statusCode = $response->status();
            $success = $response->successful();
            $responseBody = Str::limit($response->body(), 1000);
            if (! $success) {
                $error = "HTTP {$statusCode}";
            }
        } catch (Throwable $e) {
            $error = Str::limit($e->getMessage(), 500);
            Log::warning('Webhook delivery failed', [
                'webhook_id' => $webhook->id,
                'url' => $webhook->url,
                'event' => $event,
                'error' => $error,
            ]);
        }

        $durationMs = (int) round((microtime(true) - $t0) * 1000);
        $now = now()->format('Y-m-d H:i:s');

        $webhook->forceFill([
            'last_triggered_at' => $now,
            'last_status_code' => $statusCode,
            'last_error' => $error,
        ])->save();

        $delivery = WebhookDelivery::create([
            'webhook_id' => $webhook->id,
            'event' => $event,
            'status_code' => $statusCode,
            'success' => $success,
            'duration_ms' => $durationMs,
            'payload' => Str::limit((string) $body, 8000),
            'response_body' => $responseBody,
            'error' => $error,
            'created_at' => $now,
        ]);

        $this->pruneOldDeliveries($webhook->id);

        return $delivery;
    }

    private function pruneOldDeliveries(int $webhookId): void
    {
        $keepIds = WebhookDelivery::where('webhook_id', $webhookId)
            ->orderByDesc('id')
            ->limit(self::MAX_DELIVERIES_PER_WEBHOOK)
            ->pluck('id');

        if ($keepIds->isNotEmpty()) {
            WebhookDelivery::where('webhook_id', $webhookId)
                ->whereNotIn('id', $keepIds->all())
                ->delete();
        }
    }
}
