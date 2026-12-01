@extends('layouts.app')

@section('title', 'Monthly Report')
@section('subtitle', 'Summarized attendance report for '.$report['month_label'])

@section('content')
<div class="card no-print">
    <form method="GET" action="{{ route('reports') }}" class="toolbar report-toolbar" id="reportFilterForm">
        <input type="hidden" name="filtered" value="1">

        <label class="toolbar-field">
            <span>Month</span>
            <select name="month" id="reportMonth" class="select">
                @foreach ($monthOptions as $m => $count)
                    <option value="{{ $m }}" @selected($m === $selectedMonth)>
                        {{ \Carbon\Carbon::parse($m.'-01')->format('F Y') }}{{ $count > 0 ? ' ('.number_format($count).')' : '' }}
                    </option>
                @endforeach
            </select>
        </label>

        <label class="toolbar-field">
            <span>Employee</span>
            <select name="user_id" id="reportEmployee" class="select">
                <option value="" @selected($selectedUserId === '')>All employees ({{ count($employeeOptions) }})</option>
                @foreach ($employeeOptions as $id => $name)
                    <option value="{{ $id }}" @selected((string) $id === (string) $selectedUserId)>{{ $name }} (#{{ $id }})</option>
                @endforeach
            </select>
        </label>

        <label class="toolbar-field">
            <span>Late after</span>
            <input type="time" name="late_after" value="{{ $lateAfter }}" class="input" title="Arrival time after which late minutes start">
        </label>

        <label class="toolbar-field">
            <span>Early out before</span>
            <input type="time" name="early_out_before" value="{{ $earlyOutBefore }}" class="input" title="Leave blank to count arrival lateness only">
        </label>

        <button type="submit" class="btn btn-primary">Apply</button>

        <span class="spacer"></span>

        <a href="{{ route('reports.export', ['month' => $selectedMonth, 'user_id' => $selectedUserId, 'late_after' => $lateAfter, 'early_out_before' => $earlyOutBefore, 'filtered' => 1]) }}"
           class="btn btn-secondary">
            <svg viewBox="0 0 24 24"><path d="M19 9h-4V3H9v6H5l7 7 7-7zM5 18v2h14v-2H5z"/></svg>
            Download Excel (.xlsx)
        </a>

        <button type="button" class="btn btn-ghost" onclick="window.print()">Print</button>
    </form>
</div>

@if (count($report['employees']) === 0)
    <div class="card card-pad">
        <div class="empty">No employees found yet. Sync users from the terminal or receive punches first.</div>
    </div>
@else
    @if (count($report['employees']) > 1)
        <div class="sheet-tabs no-print" role="tablist" aria-label="Employee sheets">
            @foreach ($report['employees'] as $idx => $emp)
                <button type="button"
                        class="sheet-tab {{ $idx === 0 ? 'active' : '' }}"
                        data-sheet-target="sheet-{{ $emp['user_id'] }}"
                        onclick="selectReportSheet(this)">
                    {{ $emp['name'] }} <span class="muted-num">#{{ $emp['user_id'] }}</span>
                </button>
            @endforeach
            <button type="button"
                    class="sheet-tab sheet-tab-all"
                    data-sheet-target="ALL"
                    onclick="selectReportSheet(this)">
                Show all ({{ count($report['employees']) }})
            </button>
        </div>
    @endif

    @foreach ($report['employees'] as $idx => $emp)
        <div class="card report-sheet {{ count($report['employees']) > 1 && $idx > 0 ? 'is-hidden' : '' }}" id="sheet-{{ $emp['user_id'] }}">
            <div class="report-head">
                <h2>Summarized Attendance Report For the period {{ $report['period_label'] }}</h2>
            </div>

            <div class="report-emp-banner">
                <div class="report-emp-meta">
                    <div><span>Number :</span> <strong>{{ $emp['user_id'] }}</strong></div>
                    <div><span>Name :</span> <strong>{{ $emp['name'] }}</strong></div>
                </div>
                <div class="report-emp-stats">
                    <span class="badge badge-in">Present: {{ $emp['present_days'] }}</span>
                    <span class="badge {{ $emp['absent_days'] > 0 ? 'badge-out' : 'badge-neutral' }}">Absent: {{ $emp['absent_days'] }}</span>
                    <span class="badge {{ $emp['total_late_minutes'] > 0 ? 'badge-late' : 'badge-neutral' }}">Total Late: {{ $emp['total_late'] }}</span>
                </div>
            </div>

            <div class="table-wrap report-table-wrap">
                <table class="report-table">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Day</th>
                            <th class="col-center">Pr/Ab</th>
                            <th class="col-center">In</th>
                            <th class="col-center">Out</th>
                            <th class="col-center">In 2</th>
                            <th class="col-center">Out 2</th>
                            <th class="col-center">Late</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($emp['rows'] as $row)
                            <tr class="{{ $row['is_weekend'] ? 'row-weekend' : '' }}">
                                <td><code>{{ $row['date'] }}</code></td>
                                <td>{{ $row['day'] }}</td>
                                <td class="col-center">
                                    @if ($row['pr_ab'] === 'Pr')
                                        <span class="status-pr">Pr</span>
                                    @elseif ($row['pr_ab'] === 'Ab')
                                        <span class="status-ab">Ab</span>
                                    @else
                                        <span class="text-faint">-</span>
                                    @endif
                                </td>
                                <td class="col-center {{ $row['in'] === '00:00' ? 'text-faint' : '' }}"><code>{{ $row['in'] }}</code></td>
                                <td class="col-center {{ $row['out'] === '00:00' ? 'text-faint' : '' }}"><code>{{ $row['out'] }}</code></td>
                                <td class="col-center {{ $row['in_2'] === '00:00' ? 'text-faint' : '' }}"><code>{{ $row['in_2'] }}</code></td>
                                <td class="col-center {{ $row['out_2'] === '00:00' ? 'text-faint' : '' }}"><code>{{ $row['out_2'] }}</code></td>
                                <td class="col-center {{ $row['late_minutes'] > 0 ? 'status-late' : 'text-faint' }}"><code>{{ $row['late'] }}</code></td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr class="report-summary-row">
                            <td><strong>Summary</strong></td>
                            <td><strong>{{ $emp['present_days'] }} Present / {{ $emp['absent_days'] }} Absent</strong></td>
                            <td class="col-center"><strong>{{ $emp['present_days'] }} Pr</strong></td>
                            <td class="col-center text-faint">-</td>
                            <td class="col-center text-faint">-</td>
                            <td class="col-center text-faint">-</td>
                            <td class="col-center"><strong>{{ $emp['late_days'] }} Late</strong></td>
                            <td class="col-center {{ $emp['total_late_minutes'] > 0 ? 'status-late' : '' }}"><strong><code>{{ $emp['total_late'] }}</code></strong></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    @endforeach
@endif
@endsection

@push('scripts')
<script>
    document.addEventListener('DOMContentLoaded', () => {
        if (window.jQuery && jQuery.fn.select2) {
            jQuery('#reportMonth').select2({ width: '210px', dropdownAutoWidth: true });
            jQuery('#reportEmployee').select2({ width: '250px', dropdownAutoWidth: true });
        }
    });

    function selectReportSheet(btn) {
        const target = btn.getAttribute('data-sheet-target');
        document.querySelectorAll('.sheet-tab').forEach(b => b.classList.toggle('active', b === btn));
        document.querySelectorAll('.report-sheet').forEach(sheet => {
            sheet.classList.toggle('is-hidden', target !== 'ALL' && sheet.id !== target);
        });
    }
</script>
@endpush
