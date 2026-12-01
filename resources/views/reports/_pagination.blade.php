@if ($pg && $pg['last_page'] > 1)
    @php
        $startPage = max(1, $pg['current_page'] - 2);
        $endPage = min($pg['last_page'], $startPage + 4);
        $startPage = max(1, $endPage - 4);
    @endphp
    <div class="pagination {{ $class ?? '' }}">
        <div>
            Showing {{ $pg['from'] }}@if ($pg['to'] > $pg['from'])–{{ $pg['to'] }}@endif of {{ number_format($pg['total']) }} employees
            (Page {{ $pg['current_page'] }} of {{ $pg['last_page'] }})
        </div>
        <div class="pages">
            @if ($pg['current_page'] > 1)
                <a class="page-btn" href="{{ $pageUrl($pg['current_page'] - 1) }}">‹ Prev</a>
            @else
                <span class="page-btn disabled">‹ Prev</span>
            @endif

            @if ($startPage > 1)
                <a class="page-btn" href="{{ $pageUrl(1) }}">1</a>
                @if ($startPage > 2)<span class="page-ellipsis">…</span>@endif
            @endif

            @for ($p = $startPage; $p <= $endPage; $p++)
                <a class="page-btn {{ $p === $pg['current_page'] ? 'active' : '' }}" href="{{ $pageUrl($p) }}">{{ $p }}</a>
            @endfor

            @if ($endPage < $pg['last_page'])
                @if ($endPage < $pg['last_page'] - 1)<span class="page-ellipsis">…</span>@endif
                <a class="page-btn" href="{{ $pageUrl($pg['last_page']) }}">{{ $pg['last_page'] }}</a>
            @endif

            @if ($pg['current_page'] < $pg['last_page'])
                <a class="page-btn" href="{{ $pageUrl($pg['current_page'] + 1) }}">Next ›</a>
            @else
                <span class="page-btn disabled">Next ›</span>
            @endif
        </div>
    </div>
@endif
