@extends('layouts.app')

@section('title', 'Activity Log')
@section('subtitle', 'Everything people and the terminal did in this system')

@php
    // Turns a stored detail value into readable text
    $show = function ($value) use (&$show) {
        if (is_array($value)) {
            if (array_key_exists('from', $value) && array_key_exists('to', $value) && count($value) === 2) {
                return $show($value['from']).' → '.$show($value['to']);
            }
            if (array_is_list($value)) {
                return $value === [] ? '—' : implode(', ', array_map($show, $value));
            }
            $parts = [];
            foreach ($value as $k => $v) {
                $parts[] = str_replace('_', ' ', $k).': '.$show($v);
            }

            return implode(' · ', $parts);
        }
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }

        return $value === null || $value === '' ? '—' : (string) $value;
    };
@endphp

@section('content')
<div class="card">
    <form method="GET" action="{{ route('activity') }}" class="toolbar report-toolbar">
        <label class="toolbar-field">
            <span>Search</span>
            <input type="search" name="q" value="{{ $filters['q'] }}" class="input input-search" placeholder="Name, action, IP…">
        </label>
        <label class="toolbar-field">
            <span>Category</span>
            <select name="category" class="select">
                <option value="">All categories</option>
                @foreach ($categories as $key => $label)
                    <option value="{{ $key }}" @selected($filters['category'] === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="toolbar-field">
            <span>Who</span>
            <select name="user" class="select">
                <option value="">Everyone</option>
                <option value="system" @selected($filters['user'] === 'system')>System and terminal</option>
                @foreach ($users as $id => $name)
                    <option value="{{ $id }}" @selected($filters['user'] === (string) $id)>{{ $name }}</option>
                @endforeach
            </select>
        </label>
        <label class="toolbar-field">
            <span>From</span>
            <input type="date" name="from" value="{{ $filters['from'] }}" class="input">
        </label>
        <label class="toolbar-field">
            <span>To</span>
            <input type="date" name="to" value="{{ $filters['to'] }}" class="input">
        </label>
        <button type="submit" class="btn btn-primary">Apply</button>
        <a href="{{ route('activity') }}" class="btn btn-ghost">Clear</a>
        <span class="spacer"></span>
        <a href="{{ route('activity.export', array_filter($filters)) }}" class="btn btn-secondary" data-loader="download">
            <svg viewBox="0 0 24 24"><path d="M19 9h-4V3H9v6H5l7 7 7-7zM5 18v2h14v-2H5z"/></svg>
            Export CSV
        </a>
    </form>

    <div class="table-wrap" style="max-height: none;">
        <table class="activity-table">
            <thead>
                <tr>
                    <th>Time</th>
                    <th>Who</th>
                    <th>Category</th>
                    <th>What happened</th>
                    <th>IP address</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($entries as $entry)
                    @php $details = $entry->properties ? json_decode($entry->properties, true) : null; @endphp
                    <tr>
                        <td><code>{{ $entry->created_at }}</code></td>
                        <td>
                            @if ($entry->user_name)
                                <strong>{{ $entry->user_name }}</strong>
                            @elseif ($entry->user_id)
                                <span class="text-muted">Deleted login #{{ $entry->user_id }}</span>
                            @else
                                <span class="text-muted">System</span>
                            @endif
                        </td>
                        <td><span class="badge cat-badge cat-{{ $entry->category }}">{{ $categories[$entry->category] ?? $entry->category }}</span></td>
                        <td class="activity-desc">
                            {{ $entry->description }}
                            @if (is_array($details) && $details)
                                <details class="activity-details">
                                    <summary>Details</summary>
                                    <dl>
                                        @foreach ($details as $key => $value)
                                            <dt>{{ ucfirst(str_replace('_', ' ', $key)) }}</dt>
                                            <dd>{{ $show($value) }}</dd>
                                        @endforeach
                                    </dl>
                                </details>
                            @endif
                        </td>
                        <td><code class="text-muted">{{ $entry->ip ?? '—' }}</code></td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="empty"><span class="empty-msg">No activity matches these filters.</span></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="pagination">
        <div>
            @if ($entries->total() > 0)
                Showing {{ number_format($entries->firstItem()) }}–{{ number_format($entries->lastItem()) }} of {{ number_format($entries->total()) }} entries
            @else
                Showing 0 entries
            @endif
        </div>
        @if ($entries->lastPage() > 1)
            <div class="pages">
                <a class="page-btn {{ $entries->onFirstPage() ? 'disabled' : '' }}" href="{{ $entries->previousPageUrl() }}">‹ Prev</a>
                <span class="page-ellipsis">Page {{ $entries->currentPage() }} of {{ $entries->lastPage() }}</span>
                <a class="page-btn {{ $entries->hasMorePages() ? '' : 'disabled' }}" href="{{ $entries->nextPageUrl() }}">Next ›</a>
            </div>
        @endif
    </div>
</div>
@endsection
