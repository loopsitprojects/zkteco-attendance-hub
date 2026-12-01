@php
    $selectedEvents = $webhook ? ($webhook->events ?? []) : old('events', ['punch.received']);
    $selectedFields = $webhook ? ($webhook->fields ?? []) : old('fields', \App\Models\Webhook::DEFAULT_FIELDS);
    $isActive = $webhook ? $webhook->active : old('active', true);
    $prefix = $webhook ? "wh_{$webhook->id}_" : 'new_wh_';
@endphp

<div class="field">
    <label for="{{ $prefix }}name">Webhook name</label>
    <input class="input" id="{{ $prefix }}name" name="name" value="{{ $webhook ? $webhook->name : old('name') }}" placeholder="e.g. Payroll / HR API" required maxlength="100">
</div>

<div class="field">
    <label for="{{ $prefix }}url">Endpoint URL</label>
    <input class="input" type="url" id="{{ $prefix }}url" name="url" value="{{ $webhook ? $webhook->url : old('url') }}" placeholder="https://example.com/api/attendance-webhook" required maxlength="500">
    <span class="help">Attendance Hub sends an HTTP POST JSON request to this URL.</span>
</div>

<div class="field">
    <label for="{{ $prefix }}secret">Signing secret <span class="text-muted">(optional)</span></label>
    <div class="secret-row">
        <div class="password-wrap">
            <input class="input" type="password" id="{{ $prefix }}secret" name="secret" value="{{ $webhook ? $webhook->secret : old('secret') }}" placeholder="Used for X-Webhook-Signature header" autocomplete="off">
        </div>
        <button type="button" class="btn btn-ghost btn-sm" onclick="generateWebhookSecret('{{ $prefix }}secret')">Generate</button>
    </div>
    <span class="help">When set, requests include <code>X-Webhook-Signature: sha256=...</code> (HMAC-SHA256 of the raw JSON body).</span>
</div>

<div class="field">
    <label>Trigger events</label>
    <div class="check-grid">
        @foreach (\App\Models\Webhook::EVENTS as $key => $desc)
            <label class="check-card">
                <input type="checkbox" name="events[]" value="{{ $key }}" @checked(in_array($key, $selectedEvents, true))>
                <span>
                    <strong><code>{{ $key }}</code></strong>
                    <small>{{ $desc }}</small>
                </span>
            </label>
        @endforeach
    </div>
</div>

<div class="field">
    <div class="field-head-row">
        <label style="margin: 0;">Data fields to push</label>
        <div class="field-actions">
            <button type="button" class="link-btn" onclick="setWebhookFields(this, 'all')">Select all</button>
            <button type="button" class="link-btn" onclick="setWebhookFields(this, 'defaults')">Defaults</button>
            <button type="button" class="link-btn" onclick="setWebhookFields(this, 'none')">Clear</button>
        </div>
    </div>
    <div class="check-grid check-grid-2">
        @foreach (\App\Models\Webhook::FIELDS as $key => $label)
            <label class="check-card check-card-compact">
                <input type="checkbox" name="fields[]" value="{{ $key }}" @checked(in_array($key, $selectedFields, true)) onchange="updatePayloadPreview(this.closest('form'))">
                <span>
                    <strong><code>{{ $key }}</code></strong>
                    <small>{{ $label }}</small>
                </span>
            </label>
        @endforeach
    </div>
</div>

@if (! $webhook)
    <div class="field">
        <label>JSON payload preview</label>
        <pre class="payload-preview" id="newWebhookPreview"></pre>
    </div>
@endif

<div class="field">
    <label class="inline-check">
        <input type="checkbox" name="active" value="1" @checked($isActive)>
        <span>Active (enabled to push events)</span>
    </label>
</div>
