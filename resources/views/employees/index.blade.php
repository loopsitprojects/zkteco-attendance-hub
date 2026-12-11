@extends('layouts.app')

@section('title', 'Employees')
@section('subtitle', $onDeviceCount.' people enrolled on the terminal'.($offDeviceCount ? ' · '.$offDeviceCount.' more with punches only' : ''))

@php
    $canEdit = auth()->user()->isAdmin();
    $reopenEmployee = $errors->employee->any();
@endphp

@section('content')
@if ($canEdit && $unnamedCount > 0)
    <div class="alert alert-info" role="status" style="margin-bottom: 16px;">
        <strong>{{ $unnamedCount }} {{ Str::plural('person', $unnamedCount) }} {{ $unnamedCount === 1 ? 'has' : 'have' }} no name.</strong>
        They're listed first under <em>Not on terminal</em> or show “No name on device”. Click <strong>Edit</strong> to give them a name for reports and exports.
    </div>
@endif

<div class="card">
    <div class="toolbar">
        <input type="search" id="empSearch" class="input input-search" placeholder="Search name, user ID, role, department…" aria-label="Search employees">
        <div class="segmented" role="group" aria-label="Show">
            <button class="active" onclick="setEmployeeFilter('ALL', this)">All ({{ count($employees) }})</button>
            <button onclick="setEmployeeFilter('Admin', this)">Admins ({{ $adminCount }})</button>
            <button onclick="setEmployeeFilter('User', this)">Standard users ({{ $onDeviceCount - $adminCount }})</button>
            @if ($offDeviceCount)
                <button onclick="setEmployeeFilter('Off', this)">Not on terminal ({{ $offDeviceCount }})</button>
            @endif
            @if ($unnamedCount)
                <button onclick="setEmployeeFilter('Unnamed', this)">No name ({{ $unnamedCount }})</button>
            @endif
        </div>
        <span class="spacer"></span>
        <span class="text-muted" id="empCountInfo"></span>
        @if ($canEdit)
            <button type="button" class="btn btn-primary" onclick="openEmployee()">
                <svg viewBox="0 0 24 24"><path fill="currentColor" d="M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6v2z"/></svg>
                Add employee
            </button>
        @endif
    </div>

    <div class="table-wrap" tabindex="0" role="region" aria-label="Employee directory">
        <table>
            <thead>
                <tr>
                    <th style="width: 70px;">UID</th>
                    <th>User ID</th>
                    <th>Name</th>
                    <th>Role on terminal</th>
                    <th>Department</th>
                    <th>Card</th>
                    <th>Punches</th>
                    @if ($canEdit)<th><span class="sr-only">Actions</span></th>@endif
                </tr>
            </thead>
            <tbody id="empBody"></tbody>
        </table>
    </div>
</div>

@if ($canEdit)
<dialog id="employeeDialog" class="modal modal-sm" aria-labelledby="employeeTitle" onclick="if (event.target === this) this.close()">
    <form method="POST" action="{{ route('employees.save') }}">
        @csrf
        <input type="hidden" name="original_user_id" id="empOriginal" value="{{ old('original_user_id') }}">
        <div class="modal-body">
            <h2 id="employeeTitle" class="modal-title">Add employee</h2>
            <p class="text-muted" style="margin: 6px 0 16px;" id="employeeIntro"></p>

            @if ($reopenEmployee)
                <div class="alert alert-danger" role="alert" style="margin-bottom: 14px;">
                    @foreach ($errors->employee->all() as $message)<div>{{ $message }}</div>@endforeach
                </div>
            @endif

            <div class="field">
                <label for="empUserId">User ID</label>
                <input class="input" type="text" name="user_id" id="empUserId" maxlength="24" required autocomplete="off" value="{{ old('user_id') }}">
                <span class="help" id="empUserIdHelp">The number used on the terminal, e.g. 1001.</span>
            </div>
            <div class="field" style="margin-bottom: 0;">
                <label for="empName">Name</label>
                <input class="input" type="text" name="name" id="empName" maxlength="100" required autocomplete="off" value="{{ old('name') }}">
                <span class="help">Used in reports, exports and webhooks. The terminal keeps its own name; this one is kept even when the terminal reports a different one.</span>
            </div>
        </div>
        <div class="modal-foot">
            <span class="spacer"></span>
            <button type="button" class="btn btn-secondary" onclick="this.closest('dialog').close()">Cancel</button>
            <button type="submit" class="btn btn-primary" data-busy-text="Saving…">Save</button>
        </div>
    </form>
</dialog>

<dialog id="deleteEmployeeDialog" class="modal modal-sm" aria-labelledby="deleteEmployeeTitle" onclick="if (event.target === this) this.close()">
    <form method="POST" action="{{ route('employees.destroy') }}">
        @csrf
        @method('DELETE')
        <input type="hidden" name="user_id" id="delEmpId">
        <div class="modal-body">
            <h2 id="deleteEmployeeTitle" class="modal-title">Delete employee?</h2>
            <p style="margin: 8px 0 0;" id="delEmpText"></p>
            <div class="alert alert-info" id="delEmpOnTerminal" style="margin: 14px 0 0;" hidden>
                This person is still enrolled on the F22. Delete them on the F22 too
                (<strong>Menu → User Mgt.</strong>), or they come back here the next time the F22 reports them.
            </div>
            <label class="checkbox" id="delEmpPunchesRow" style="margin-top: 14px;">
                <input type="checkbox" name="delete_punches" value="1" id="delEmpPunches" onchange="updateDeleteEmployee()">
                <span>Also delete their <strong id="delEmpCount"></strong> punches</span>
            </label>
            <p class="help" id="delEmpHelp" style="margin: 6px 0 0;"></p>
        </div>
        <div class="modal-foot">
            <span class="spacer"></span>
            <button type="button" class="btn btn-secondary" onclick="this.closest('dialog').close()" autofocus>Cancel</button>
            <button type="submit" class="btn btn-danger-solid" id="delEmpSubmit" data-busy-text="Deleting…">Delete</button>
        </div>
    </form>
</dialog>
@endif
@endsection

@push('scripts')
<script>
    const rawEmployees = @json($employees);
    const canEditEmployees = @json($canEdit);
    let empFilter = 'ALL';
    let filteredEmployees = [...rawEmployees];

    document.getElementById('empSearch').addEventListener('input', filterEmployees);
    renderEmployees();

    function setEmployeeFilter(filter, btn) {
        empFilter = filter;
        document.querySelectorAll('.segmented button').forEach(c => c.classList.toggle('active', c === btn));
        filterEmployees();
    }

    function filterEmployees() {
        const query = (document.getElementById('empSearch').value || '').toLowerCase().trim();
        filteredEmployees = rawEmployees.filter(u => {
            if (empFilter === 'Admin' && !(u.on_device && u.role === 'Admin')) return false;
            if (empFilter === 'User' && !(u.on_device && u.role !== 'Admin')) return false;
            if (empFilter === 'Off' && u.on_device) return false;
            if (empFilter === 'Unnamed' && u.has_name) return false;
            if (query && ![u.name, u.user_id, u.role, u.group].join(' ').toLowerCase().includes(query)) return false;
            return true;
        });
        renderEmployees();
    }

    function roleBadge(u) {
        if (!u.on_device) return '<span class="badge badge-out" title="Has punches, but is not enrolled on the terminal now">Not on terminal</span>';
        if (u.role === 'Admin') return '<span class="badge badge-admin">Administrator</span>';
        return `<span class="badge badge-user">${u.role === 'User' ? 'Standard user' : escapeHtml(u.role)}</span>`;
    }

    function renderEmployees() {
        const tbody = document.getElementById('empBody');
        const cols = canEditEmployees ? 8 : 7;
        document.getElementById('empCountInfo').textContent = `Showing ${filteredEmployees.length} of ${rawEmployees.length}`;
        if (filteredEmployees.length === 0) {
            tbody.innerHTML = `<tr><td colspan="${cols}" class="empty"><span class="empty-msg">${rawEmployees.length ? 'No employees match the search.' : 'No employees saved yet. Run a sync from the terminal.'}</span></td></tr>`;
            return;
        }
        tbody.innerHTML = filteredEmployees.map((u, i) => `
            <tr>
                <td class="muted-num">${u.uid !== null ? '#' + u.uid : '—'}</td>
                <td><strong>${escapeHtml(u.user_id)}</strong></td>
                <td>${u.has_name ? personCell(u.name) : `<span class="text-muted">${personCell(u.name)}</span>`}${u.name_set_here ? ' <span class="badge badge-xs badge-neutral" title="Name set on this website">Edited</span>' : ''}</td>
                <td>${roleBadge(u)}</td>
                <td>${u.group ? `<span class="badge badge-neutral">Dept ${escapeHtml(u.group)}</span>` : '<span class="text-muted">—</span>'}</td>
                <td>${u.card && u.card !== '0' ? `<code>${escapeHtml(u.card)}</code>` : '<span class="text-muted">None</span>'}</td>
                <td>${u.punches ? `${u.punches.toLocaleString()} <span class="text-muted" style="font-size: 12px;">· last ${escapeHtml(u.last_punch)}</span>` : '<span class="text-muted">—</span>'}</td>
                ${canEditEmployees ? `<td class="row-actions">
                    <button type="button" class="btn btn-ghost btn-sm" onclick="openEmployee(filteredEmployees[${i}])">Edit</button>
                    <button type="button" class="btn btn-danger btn-sm" onclick="openDeleteEmployee(filteredEmployees[${i}])" aria-label="Delete ${escapeHtml(u.has_name ? u.name : '#' + u.user_id)}">Delete</button>
                </td>` : ''}
            </tr>`).join('');
    }

    function openEmployee(u) {
        const dialog = document.getElementById('employeeDialog');
        const id = document.getElementById('empUserId');
        document.getElementById('employeeTitle').textContent = u ? 'Edit employee' : 'Add employee';
        document.getElementById('employeeIntro').textContent = u
            ? `User ID ${u.user_id}${u.on_device ? ', enrolled on the terminal' : ', not on the terminal now'}.`
            : 'Add someone who isn’t enrolled on the terminal, or give a name to a user ID that appears in the punches.';
        document.getElementById('empOriginal').value = u ? u.user_id : '';
        id.value = u ? u.user_id : '';
        id.readOnly = !!u;
        document.getElementById('empUserIdHelp').hidden = !!u;
        document.getElementById('empName').value = u && u.has_name ? u.name : '';
        dialog.querySelector('.alert-danger')?.remove();
        dialog.showModal();
        (u ? document.getElementById('empName') : id).focus();
    }

    let deletingEmployee = null;

    function openDeleteEmployee(u) {
        deletingEmployee = u;
        const label = u.has_name ? `${u.name} (#${u.user_id})` : `#${u.user_id}`;
        document.getElementById('delEmpId').value = u.user_id;
        document.getElementById('delEmpText').textContent = `${label} will be removed from the Employees list, the Monthly Report and the employee pickers on this website.`;
        document.getElementById('delEmpOnTerminal').hidden = !u.on_device;
        document.getElementById('delEmpPunchesRow').hidden = !u.punches;
        document.getElementById('delEmpCount').textContent = (u.punches || 0).toLocaleString();
        document.getElementById('delEmpPunches').checked = false;
        updateDeleteEmployee();
        document.getElementById('deleteEmployeeDialog').showModal();
    }

    function updateDeleteEmployee() {
        const u = deletingEmployee;
        const all = document.getElementById('delEmpPunches').checked;
        document.getElementById('delEmpHelp').textContent = !u.punches
            ? 'They have no punches saved.'
            : all
                ? 'Their punches are deleted for good. This can’t be undone, and a re-send from the F22 won’t bring them back.'
                : 'Their punches stay saved and still show on the Attendance page. Add the employee again to bring them back.';
        document.getElementById('delEmpSubmit').textContent = all ? `Delete employee and ${u.punches.toLocaleString()} punches` : 'Delete employee';
    }

    @if ($canEdit && $reopenEmployee)
        // Show the form again with the error after a failed save
        document.addEventListener('DOMContentLoaded', () => {
            const dialog = document.getElementById('employeeDialog');
            const original = document.getElementById('empOriginal').value;
            document.getElementById('employeeTitle').textContent = original ? 'Edit employee' : 'Add employee';
            document.getElementById('empUserId').readOnly = !!original;
            dialog.showModal();
        });
    @endif
</script>
@endpush
