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
        foreach ($webhooks as $webhook) {
            if (! $webhook->subscribesTo($event)) {
                continue;
            }
            $this->deliver($webhook, $event, $records);
        }
    }

    /** Sends a sample test payload to verify connectivity and selected fields. */
    public function sendTest(Webhook $webhook, ?string $deviceSerial = null): WebhookDelivery
    {
        $event = ($webhook->events ?? [])[0] ?? 'punch.received';
        $sample = $event === 'employee.updated'
            ? [[
                'user_id' => '000207',
                'employee_name' => 'Test Employee',
                'role' => 0,
                'card' => '12345678',
                'group_name' => '1',
                'device_serial' => $deviceSerial ?: 'TEST_SERIAL',
            ]]
            : [[
                'user_id' => '000207',
                'employee_name' => 'Test Employee',
                'punch_state' => 'CHECK IN',
                'punch_time' => now()->format('Y-m-d H:i:s'),
                'verify_type' => 'Fingerprint',
                'raw_status' => 1,
                'raw_punch' => 0,
                'source' => 'test',
                'device_serial' => $deviceSerial ?: 'TEST_SERIAL',
            ]];

        return $this->deliver($webhook, $event, $sample);
    }

    private function deliver(Webhook $webhook, string $event, array $records): WebhookDelivery
    {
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
