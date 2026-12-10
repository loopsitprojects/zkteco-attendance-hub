{{-- Manual In / Out editor for one person-day (administrators only). Needs $employeeOptions. --}}
@php
    $editFields = ['in' => 'In', 'out' => 'Out', 'in_2' => 'In 2', 'out_2' => 'Out 2'];
    $editErrorKeys = ['user_id', 'date', 'in', 'out', 'in_2', 'out_2', 'reason'];
    $reopenEdit = old('reason') !== null && collect($editErrorKeys)->contains(fn ($k) => $errors->has($k));
@endphp
<dialog id="editDayDialog" class="modal" aria-labelledby="editDayTitle">
    <form method="POST" action="{{ route('attendance.day.update') }}" id="editDayForm">
        @csrf
        @method('PUT')
        <div class="modal-head">
            <div>
                <h2 id="editDayTitle">Edit In / Out times</h2>
                <p>Changes are saved as manual punches and recorded in the activity log.</p>
            </div>
            <button type="button" class="icon-btn" onclick="closeEditDay()" aria-label="Close">
                <svg viewBox="0 0 24 24" width="18" height="18"><path fill="currentColor" d="M19 6.41 17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg>
            </button>
        </div>

        <div class="modal-body">
            @if ($reopenEdit)
                <div class="alert alert-danger" role="alert" style="margin-bottom: 14px;">
                    @foreach ($editErrorKeys as $key)
                        @foreach ($errors->get($key) as $message)<div>{{ $message }}</div>@endforeach
                    @endforeach
                </div>
            @endif

            <div class="form-row">
                <div class="field">
                    <label for="editDayUser">Employee</label>
                    <select name="user_id" id="editDayUser" class="select" required onchange="loadEditDay()">
                        <option value="">Choose an employee…</option>
                        @foreach ($employeeOptions as $id => $name)
                            <option value="{{ $id }}">{{ $name }} (#{{ $id }})</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="editDayDate">Date</label>
                    <input type="date" name="date" id="editDayDate" class="input" required max="{{ now()->format('Y-m-d') }}" onchange="loadEditDay()">
                </div>
            </div>

            <div class="edit-day-current" id="editDayCurrent" aria-live="polite">Choose an employee and a date.</div>

            <div class="edit-day-times">
                @foreach ($editFields as $key => $label)
                    <div class="field">
                        <label for="editDay_{{ $key }}">{{ $label }}</label>
                        <input type="time" name="{{ $key }}" id="editDay_{{ $key }}" class="input">
                    </div>
                @endforeach
            </div>
            <p class="help" style="margin: -6px 0 14px;">Leave a box empty for no punch. Fill them in order: In, Out, In 2, Out 2. Empty all four to mark the day absent.</p>

            <div class="field" style="margin-bottom: 0;">
                <label for="editDayReason">Reason</label>
                <input type="text" name="reason" id="editDayReason" class="input" maxlength="255" required placeholder="e.g. Forgot to punch out, approved by manager">
            </div>
        </div>

        <div class="modal-foot">
            <button type="button" class="btn btn-ghost" onclick="clearEditDayTimes()">Empty all times</button>
            <span class="spacer"></span>
            <button type="button" class="btn btn-secondary" onclick="closeEditDay()">Cancel</button>
            <button type="submit" class="btn btn-primary">Save times</button>
        </div>
    </form>
</dialog>

@push('scripts')
<script>
    const editDayUrl = @json(route('attendance.day'));
    const editDayKeys = ['in', 'out', 'in_2', 'out_2'];
    let editDayRequest = 0;

    function openEditDay(userId, date, values) {
        document.getElementById('editDayUser').value = userId || '';
        document.getElementById('editDayDate').value = date || @json(now()->format('Y-m-d'));
        document.getElementById('editDayReason').value = values?.reason ?? '';
        document.getElementById('editDayDialog').showModal();
        loadEditDay(values);
    }

    function closeEditDay() {
        document.getElementById('editDayDialog').close();
    }

    function clearEditDayTimes() {
        editDayKeys.forEach(k => document.getElementById('editDay_' + k).value = '');
    }

    // Shows the day's saved punches and fills the boxes with what the report shows
    async function loadEditDay(values) {
        const userId = document.getElementById('editDayUser').value;
        const date = document.getElementById('editDayDate').value;
        const box = document.getElementById('editDayCurrent');
        if (!userId || !date) {
            box.textContent = 'Choose an employee and a date.';
            if (!values) clearEditDayTimes();
            return;
        }
        const request = ++editDayRequest;
        box.innerHTML = Loader.markup('Loading saved punches…', 'sm');
        try {
            const res = await fetch(`${editDayUrl}?user_id=${encodeURIComponent(userId)}&date=${encodeURIComponent(date)}`, { headers: { Accept: 'application/json' } });
            if (!res.ok) throw new Error('HTTP ' + res.status);
            const day = await res.json();
            if (request !== editDayRequest) return;

            editDayKeys.forEach(k => document.getElementById('editDay_' + k).value = values ? (values[k] ?? '') : day.fields[k]);
            if (day.punches.length === 0) {
                box.innerHTML = '<span class="text-muted">No punches saved for this day.</span>';
                return;
            }
            const chips = day.punches.map(p => `<span class="badge ${p.source === 'manual' ? 'badge-admin' : 'badge-neutral'}" title="${escapeHtml(p.method)}">${escapeHtml(p.time)}${p.source === 'manual' ? ' · manual' : ''}</span>`).join(' ');
            const extra = day.punches.length > 4
                ? `<div class="help" style="margin-top: 6px;">This day has ${day.punches.length} punches. Saving keeps only the four times below.</div>`
                : '';
            box.innerHTML = `<span class="text-muted">Saved punches:</span> ${chips}${extra}`;
        } catch (err) {
            if (request === editDayRequest) box.textContent = 'Could not load saved punches: ' + err.message;
        }
    }

    // Closes when the backdrop is clicked
    document.getElementById('editDayDialog').addEventListener('click', e => {
        if (e.target.id === 'editDayDialog') closeEditDay();
    });

    @if ($reopenEdit)
        @php $editOld = ['in' => old('in'), 'out' => old('out'), 'in_2' => old('in_2'), 'out_2' => old('out_2'), 'reason' => old('reason')]; @endphp
        document.addEventListener('DOMContentLoaded', () => openEditDay(@json(old('user_id')), @json(old('date')), @json($editOld)));
    @endif
</script>
@endpush
