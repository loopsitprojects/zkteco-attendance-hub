@extends('layouts.app')

@section('title', 'Webhooks')
@section('subtitle', 'Push selected attendance & employee data to external URLs')

@section('content')
<div class="grid-2 webhook-grid">
    <div class="webhook-list">
        <div class="card">
            <div class="card-header">
                <div>
                    <h2>Configured webhooks ({{ $webhooks->count() }})</h2>
                    <p>Each webhook receives only its selected events and data fields.</p>
                </div>
            </div>

            @if ($webhooks->isEmpty())
                <div class="card-body">
                    <div class="empty">No webhooks created yet. Add one using the form on the right.</div>
                </div>
            @else
                <div class="webhook-items">
                    @foreach ($webhooks as $wh)
                        <div class="webhook-item">
                            <div class="webhook-item-head">
                                <div>
                                    <div class="webhook-title-row">
                                        <strong>{{ $wh->name }}</strong>
                                        @if ($wh->active)
                                            <span class="badge badge-in">Active</span>
                                        @else
                                            <span class="badge badge-neutral">Paused</span>
                                        @endif

                                        @if ($wh->last_triggered_at)
                                            @if ($wh->last_status_code && $wh->last_status_code >= 200 && $wh->last_status_code < 300)
                                                <span class="badge badge-in">HTTP {{ $wh->last_status_code }}</span>
                                            @else
                                                <span class="badge badge-late">{{ $wh->last_error ?: 'Failed' }}</span>
                                            @endif
                                        @else
                                            <span class="badge badge-neutral">Not triggered</span>
                                        @endif
                                    </div>
                                    <div class="webhook-url"><code>{{ $wh->url }}</code></div>
                                </div>

                                <div class="webhook-actions">
                                    <button type="button"
                                            class="btn btn-secondary btn-sm"
                                            data-test-url="{{ route('webhooks.test', $wh) }}"
                                            onclick="sendWebhookTest({{ $wh->id }}, this)">
                                        Send test
                                    </button>
                                    <form method="POST"
                                          action="{{ route('webhooks.destroy', $wh) }}"
                                          onsubmit="return confirm({{ \Illuminate\Support\Js::from('Delete webhook "'.$wh->name.'"?') }});">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                                    </form>
                                </div>
                            </div>

                            <div class="webhook-tags">
                                <span class="text-muted">Events:</span>
                                @foreach ($wh->events ?? [] as $ev)
                                    <span class="badge badge-user"><code>{{ $ev }}</code></span>
                                @endforeach
                            </div>
                            <div class="webhook-tags">
                                <span class="text-muted">Fields ({{ count($wh->fields ?? []) }}):</span>
                                @foreach ($wh->fields ?? [] as $f)
                                    <span class="badge badge-neutral"><code>{{ $f }}</code></span>
                                @endforeach
                            </div>

                            <div class="inline-status" id="wh-test-status-{{ $wh->id }}"></div>

                            <div class="webhook-disclosures">
                                <details>
                                    <summary>Edit configuration &amp; fields</summary>
                                    <form method="POST" action="{{ route('webhooks.update', $wh) }}" class="webhook-edit-form">
                                        @csrf
                                        @method('PUT')
                                        @include('webhooks._form_fields', ['webhook' => $wh])
                                        <button type="submit" class="btn btn-primary btn-sm">Save changes</button>
                                    </form>
                                </details>

                                <details>
                                    <summary>Recent deliveries ({{ $wh->deliveries->count() }})</summary>
                                    @if ($wh->deliveries->isEmpty())
                                        <p class="text-muted" style="margin: 10px 0 0;">No deliveries recorded yet.</p>
                                    @else
                                        <div class="table-wrap" style="margin-top: 10px;">
                                            <table class="delivery-table">
                                                <thead>
                                                    <tr>
                                                        <th>Time</th>
                                                        <th>Event</th>
                                                        <th>Status</th>
                                                        <th>Duration</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    @foreach ($wh->deliveries as $del)
                                                        <tr>
                                                            <td><code>{{ $del->created_at?->format('Y-m-d H:i:s') }}</code></td>
                                                            <td><code>{{ $del->event }}</code></td>
                                                            <td>
                                                                @if ($del->success)
                                                                    <span class="badge badge-in">HTTP {{ $del->status_code }}</span>
                                                                @else
                                                                    <span class="badge badge-late">{{ $del->error ?: 'Error' }}</span>
                                                                @endif
                                                            </td>
                                                            <td>{{ $del->duration_ms !== null ? $del->duration_ms.' ms' : '—' }}</td>
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                    @endif
                                </details>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <div>
                <h2>Create webhook</h2>
                <p>Choose which events trigger the push and which fields are included.</p>
            </div>
        </div>
        <div class="card-body">
            <form method="POST" action="{{ route('webhooks.store') }}" id="createWebhookForm">
                @csrf
                @include('webhooks._form_fields', ['webhook' => null])
                <button type="submit" class="btn btn-primary">Create webhook</button>
            </form>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
    const sampleRecord = {
        user_id: '000207',
        employee_name: 'Kavindi Witharana',
        date: '01/10/2026',
        day: 'Working Day',
        pr_ab: 'Pr',
        in: '09:30',
        out: '16:53',
        in_2: '00:00',
        out_2: '00:00',
        late: '00:07',
        punch_state: 'CHECK IN',
        punch_time: '2026-10-01 09:30:00',
        verify_type: 'Fingerprint',
        source: 'push',
        device_serial: 'JJA1240201579',
        raw_status: 1,
        raw_punch: 0,
        role: 0,
        card: '12345678',
        group_name: '1',
    };
    const defaultFields = @json(\App\Models\Webhook::DEFAULT_FIELDS);

    document.addEventListener('DOMContentLoaded', () => {
        const createForm = document.getElementById('createWebhookForm');
        if (createForm) {
            createForm.querySelectorAll('input[name="events[]"]').forEach(cb => {
                cb.addEventListener('change', () => updatePayloadPreview(createForm));
            });
            updatePayloadPreview(createForm);
        }
    });

    function setWebhookFields(btn, mode) {
        const form = btn.closest('form');
        form.querySelectorAll('input[name="fields[]"]').forEach(cb => {
            if (mode === 'all') cb.checked = true;
            else if (mode === 'defaults') cb.checked = defaultFields.includes(cb.value);
            else cb.checked = false;
        });
        updatePayloadPreview(form);
    }

    function updatePayloadPreview(form) {
        const preview = form ? form.querySelector('#newWebhookPreview') : null;
        if (!preview) return;
        const checkedEvents = Array.from(form.querySelectorAll('input[name="events[]"]:checked')).map(c => c.value);
        const checkedFields = Array.from(form.querySelectorAll('input[name="fields[]"]:checked')).map(c => c.value);
        const dataRow = {};
        checkedFields.forEach(f => {
            if (Object.prototype.hasOwnProperty.call(sampleRecord, f)) {
                dataRow[f] = sampleRecord[f];
            }
        });
        preview.textContent = JSON.stringify({
            event: checkedEvents[0] || 'punch.received',
            webhook_id: 1,
            sent_at: new Date().toISOString(),
            count: 1,
            data: [dataRow],
        }, null, 2);
    }

    function generateWebhookSecret(inputId) {
        const bytes = new Uint8Array(24);
        crypto.getRandomValues(bytes);
        const hex = Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
        const input = document.getElementById(inputId);
        if (input) {
            input.value = hex;
            input.type = 'text';
        }
    }

    async function sendWebhookTest(id, btn) {
        const statusEl = document.getElementById('wh-test-status-' + id);
        btn.disabled = true;
        statusEl.textContent = 'Sending test payload…';
        statusEl.className = 'inline-status text-muted';

        try {
            const url = btn.getAttribute('data-test-url');
            const res = await fetch(url, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': window.App.csrf,
                    'Accept': 'application/json',
                },
            });
            const data = await res.json();
            statusEl.textContent = data.message || 'Done';
            statusEl.className = 'inline-status ' + (data.success ? 'status-pr' : 'status-ab');
        } catch (err) {
            statusEl.textContent = 'Test request failed: ' + err.message;
            statusEl.className = 'inline-status status-ab';
        } finally {
            btn.disabled = false;
        }
    }
</script>
@endpush
