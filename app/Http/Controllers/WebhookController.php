<?php

namespace App\Http\Controllers;

use App\Models\ApiToken;
use App\Models\Webhook;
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

        return back()->with('success', "Webhook \"{$webhook->name}\" created.");
    }

    public function update(Request $request, Webhook $webhook)
    {
        $data = $this->validated($request);
        $webhook->update($data);

        return back()->with('success', "Saved changes for webhook \"{$webhook->name}\".");
    }

    public function test(Webhook $webhook, WebhookDispatcher $dispatcher, AttendanceStore $store)
    {
        $serial = $store->deviceState()['serialNumber'] ?? null;
        $delivery = $dispatcher->sendTest($webhook, $serial);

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

        return back()->with('success', "Deleted webhook \"{$name}\".");
    }

    public function storeToken(Request $request)
    {
        $data = $request->validate([
            'token_name' => ['required', 'string', 'max:100'],
        ]);

        [$token, $plain] = ApiToken::issue($data['token_name']);

        return back()
            ->with('success', "API token \"{$token->name}\" created. Copy it now — it will not be shown again.")
            ->with('new_api_token', $plain);
    }

    public function destroyToken(ApiToken $token)
    {
        $name = $token->name;
        $token->delete();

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
