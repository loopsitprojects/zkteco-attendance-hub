@extends('layouts.app')

@section('title', 'Monthly Report')
@section('subtitle', 'Summarized attendance report for '.$report['month_label'])

@section('content')
@php $canEdit = auth()->user()->isAdmin(); @endphp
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
            <span>From date</span>
            <input type="date" name="from_date" id="reportFromDate" value="{{ $fromDate }}" class="input" title="Optional start date (overrides Month)">
        </label>

        <label class="toolbar-field">
            <span>To date</span>
            <input type="date" name="to_date" id="reportToDate" value="{{ $toDate }}" class="input" title="Optional end date (overrides Month)">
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

        <label class="toolbar-field">
            <span>Per page</span>
            <select name="per_page" id="reportPerPage" class="select" onchange="this.form.submit()">
                @foreach ([1, 5, 10, 25] as $size)
                    <option value="{{ $size }}" @selected($perPage === $size)>{{ $size }} {{ $size === 1 ? 'employee' : 'employees' }}</option>
                @endforeach
            </select>
        </label>

        <button type="submit" class="btn btn-primary">Apply</button>

        <span class="spacer"></span>

        @php
            $exportParams = [
                'month' => $selectedMonth,
                'from_date' => $fromDate,
                'to_date' => $toDate,
                'user_id' => $selectedUserId,
                'late_after' => $lateAfter,
                'early_out_before' => $earlyOutBefore,
                'filtered' => 1,
            ];
        @endphp

        <a href="{{ route('reports.export', $exportParams + ['format' => 'csv']) }}" data-loader="download"
           class="btn btn-secondary">
            <svg viewBox="0 0 24 24"><path d="M19 9h-4V3H9v6H5l7 7 7-7zM5 18v2h14v-2H5z"/></svg>
            Download CSV
        </a>

        <a href="{{ route('reports.export', $exportParams + ['format' => 'xlsx']) }}" data-loader="download"
           class="btn btn-secondary">
            <svg viewBox="0 0 24 24"><path d="M19 9h-4V3H9v6H5l7 7 7-7zM5 18v2h14v-2H5z"/></svg>
            Download Excel (.xlsx)
        </a>

        @if (auth()->user()->isAdmin() && $reportWebhookCount > 0)
            <button type="submit"
                    form="reportPushForm"
                    class="btn btn-secondary"
                    title="Push this report's rows to active attendance.report webhooks">
                Push to Webhook ({{ $reportWebhookCount }})
            </button>
        @endif

        <button type="button" class="btn btn-ghost" onclick="window.print()">Print</button>
    </form>
    @if (\App\Services\WorkDay::start() !== \App\Services\WorkDay::DEFAULT)
        <p class="help" style="margin: -6px 0 14px;">Each day runs from {{ \App\Services\WorkDay::start() }} to {{ \App\Services\WorkDay::start() }} the next morning, so punches after midnight stay with the shift they belong to.@if (auth()->user()?->isAdmin()) <a href="{{ route('settings') }}#working-day">Change</a>@endif</p>
    @endif

    @if (auth()->user()->isAdmin() && $reportWebhookCount > 0)
        <form method="POST" action="{{ route('reports.push') }}" id="reportPushForm" style="display: none;">
            @csrf
            <input type="hidden" name="filtered" value="1">
            <input type="hidden" name="month" value="{{ $selectedMonth }}">
            <input type="hidden" name="from_date" value="{{ $fromDate }}">
            <input type="hidden" name="to_date" value="{{ $toDate }}">
            <input type="hidden" name="user_id" value="{{ $selectedUserId }}">
            <input type="hidden" name="late_after" value="{{ $lateAfter }}">
            <input type="hidden" name="early_out_before" value="{{ $earlyOutBefore }}">
        </form>
    @endif

    @php
        $pg = $report['pagination'] ?? null;
        $pageUrl = fn (int $p) => route('reports', $exportParams + [
            'per_page' => $perPage,
            'page' => $p,
        ]);
    @endphp

    @include('reports._pagination', ['pg' => $pg, 'pageUrl' => $pageUrl, 'class' => 'report-pagination'])
</div>

@if (count($report['employees']) === 0)
    <div class="card card-pad">
        <div class="empty">No employees found yet. Sync users from the terminal or receive punches first.</div>
    </div>
@else
    @foreach ($report['employees'] as $emp)
        <div class="card report-sheet" id="sheet-{{ $emp['user_id'] }}">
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
                            @if ($canEdit)<th class="col-center no-print"><span class="sr-only">Edit</span></th>@endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($emp['rows'] as $row)
                            <tr class="{{ $row['is_weekend'] ? 'row-weekend' : '' }}">
                                <td><code>{{ $row['date'] }}</code>@if ($row['edited']) <span class="badge badge-admin badge-xs" title="Changed by hand. See the activity log.">Edited</span>@endif</td>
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
                                @if ($canEdit)
                                    <td class="col-center no-print">
                                        <button type="button" class="link-btn" onclick="openEditDay(@js($emp['user_id']), @js($row['iso_date']))" aria-label="Edit In and Out times for {{ $row['date'] }}">Edit</button>
                                    </td>
                                @endif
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
                            @if ($canEdit)<td class="no-print"></td>@endif
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    @endforeach

    @if ($pg && $pg['last_page'] > 1)
        <div class="card no-print">
            @include('reports._pagination', ['pg' => $pg, 'pageUrl' => $pageUrl])
        </div>
    @endif
@endif

@if ($canEdit)
    @include('attendance._edit_day')
@endif
@endsection

@push('scripts')
<script>
    document.addEventListener('DOMContentLoaded', () => {
        const form = document.getElementById('reportFilterForm');
        const submitForm = () => form.submit();
        const onMonthChange = () => {
            document.getElementById('reportFromDate').value = '';
            document.getElementById('reportToDate').value = '';
            form.submit();
        };

        if (window.jQuery && jQuery.fn.select2) {
            jQuery('#reportMonth').select2({ width: '210px', dropdownAutoWidth: true }).on('change', onMonthChange);
            jQuery('#reportEmployee').select2({ width: '260px', dropdownAutoWidth: true }).on('change', submitForm);
        } else {
            document.getElementById('reportMonth').addEventListener('change', onMonthChange);
            document.getElementById('reportEmployee').addEventListener('change', submitForm);
        }
    });
</script>
@endpush
