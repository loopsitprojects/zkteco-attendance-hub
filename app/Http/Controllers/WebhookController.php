<?php

namespace App\Http\Controllers;

use App\Models\ApiToken;
use App\Models\Webhook;
use App\Services\ActivityLog;
use App\Services\AttendanceStore;
use App\Services\WebhookDispatcher;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WebhookController extends Controller
{
    public function index()
    {
        $webhooks = Webhook::with(['deliveries' => fn ($q) => $q->limit(10)])
            ->orderBy('name')
            ->get();

        $apiTokens = ApiToken::latest('id')->get();

        return view('webhooks.index', [
            'webhooks' => $webhooks,
            'apiTokens' => $apiTokens,
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $webhook = Webhook::create($data);
        ActivityLog::record('webhooks', 'webhook.created', "Created the webhook \"{$webhook->name}\" ({$webhook->url})",
            ['url' => $webhook->url, 'events' => $data['events'], 'active' => $data['active']], "webhook:{$webhook->id}");

        return back()->with('success', "Webhook \"{$webhook->name}\" created.");
    }

    public function update(Request $request, Webhook $webhook)
    {
        $data = $this->validated($request);
        $before = $webhook->only(['name', 'url', 'events', 'fields', 'active']);
        $webhook->update($data);

        $changes = ActivityLog::changes($before, array_intersect_key($data, $before));
        if ($webhook->wasChanged('secret')) {
            $changes['secret'] = 'changed';   // a password: never stored in the log
        }
        if ($changes) {
            ActivityLog::record('webhooks', 'webhook.updated', "Changed the webhook \"{$webhook->name}\": ".implode(', ', array_keys($changes)), $changes, "webhook:{$webhook->id}");
        }

        return back()->with('success', "Saved changes for webhook \"{$webhook->name}\".");
    }

    public function test(Webhook $webhook, WebhookDispatcher $dispatcher, AttendanceStore $store)
    {
        $serial = $store->deviceState()['serialNumber'] ?? null;
        $delivery = $dispatcher->sendTest($webhook, $serial);
        ActivityLog::record('webhooks', 'webhook.tested', "Sent a test to the webhook \"{$webhook->name}\": ".($delivery->success ? "HTTP {$delivery->status_code}" : 'failed'),
            ['status_code' => $delivery->status_code, 'error' => $delivery->error, 'duration_ms' => $delivery->duration_ms], "webhook:{$webhook->id}");

        return response()->json([
            'success' => $delivery->success,
            'status_code' => $delivery->status_code,
            'duration_ms' => $delivery->duration_ms,
            'message' => $delivery->success
                ? "Test delivered: HTTP {$delivery->status_code} ({$delivery->duration_ms} ms)."
                : 'Test failed: '.($delivery->error ?: 'No response')." ({$delivery->duration_ms} ms).",
        ]);
    }

    public function destroy(Webhook $webhook)
    {
        $name = $webhook->name;
        $webhook->delete();
        ActivityLog::record('webhooks', 'webhook.deleted', "Deleted the webhook \"{$name}\"", ['url' => $webhook->url], "webhook:{$webhook->id}");

        return back()->with('success', "Deleted webhook \"{$name}\".");
    }

    public function storeToken(Request $request)
    {
        $data = $request->validate([
            'token_name' => ['required', 'string', 'max:100'],
            'can_write' => ['nullable', 'boolean'],
        ]);
        $canWrite = (bool) ($data['can_write'] ?? false);

        [$token, $plain] = ApiToken::issue($data['token_name'], $canWrite);
        ActivityLog::record('webhooks', 'api_token.created',
            "Created the API token \"{$token->name}\" (".($canWrite ? 'read & write' : 'read only').')',
            ['can_write' => $canWrite], "api_token:{$token->id}");

        return back()
            ->with('success', "API token \"{$token->name}\" created. Copy it now — it will not be shown again.")
            ->with('new_api_token', $plain);
    }

    /** Turns a token's write access on or off. */
    public function updateToken(Request $request, ApiToken $token)
    {
        $canWrite = (bool) $request->validate(['can_write' => ['required', 'boolean']])['can_write'];
        if ($token->can_write === $canWrite) {
            return back()->with('success', "No change: \"{$token->name}\" is already ".($canWrite ? 'read & write.' : 'read only.'));
        }

        $token->update(['can_write' => $canWrite]);
        ActivityLog::record('webhooks', 'api_token.updated',
            ($canWrite ? 'Turned on write access for' : 'Turned off write access for')." the API token \"{$token->name}\"",
            ['can_write' => ['from' => ! $canWrite, 'to' => $canWrite]], "api_token:{$token->id}");

        return back()->with('success', $canWrite
            ? "\"{$token->name}\" can now change data through the API."
            : "\"{$token->name}\" is now read only.");
    }

    public function destroyToken(ApiToken $token)
    {
        $name = $token->name;
        $token->delete();
        ActivityLog::record('webhooks', 'api_token.revoked', "Revoked the API token \"{$name}\"", subject: "api_token:{$token->id}");

        return back()->with('success', "Revoked API token \"{$name}\".");
    }

    private function validated(Request $request): array
    {
        $v = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'url' => ['required', 'url:http,https', 'max:500'],
            'secret' => ['nullable', 'string', 'max:255'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => [Rule::in(array_keys(Webhook::EVENTS))],
            'fields' => ['required', 'array', 'min:1'],
            'fields.*' => [Rule::in(array_keys(Webhook::FIELDS))],
        ], [
            'events.required' => 'Select at least one trigger event to push.',
            'fields.required' => 'Select at least one data field to include in the payload.',
        ]);

        $v['events'] = array_values(array_unique($v['events']));
        $v['fields'] = array_values(array_unique($v['fields']));
        $v['active'] = $request->boolean('active');
        $v['secret'] = trim((string) ($v['secret'] ?? '')) ?: null;

        return $v;
    }
}
