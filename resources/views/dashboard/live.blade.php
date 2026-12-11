<div class="card">
    <div class="card-header">
        <div>
            <h2>Live punches</h2>
            <p>Saved the moment someone scans. Refreshes every 2 seconds.</p>
        </div>
        <div style="display: flex; gap: 8px; align-items: center;">
            <span class="badge badge-idle" id="liveStatusPill">Checking listener…</span>
            <button class="btn btn-secondary btn-sm" onclick="clearLiveFeed()">Clear view</button>
        </div>
    </div>
    <div class="table-wrap" tabindex="0" role="region" aria-label="Live punches">
        <table>
            <thead>
                <tr>
                    <th style="width: 50px;">#</th>
                    <th>User ID</th>
                    <th>Employee</th>
                    <th>State</th>
                    <th>Method</th>
                    <th>Punch time</th>
                </tr>
            </thead>
            <tbody id="realtimeBody">
                <tr><td colspan="6" class="empty"><x-loader label="Loading live punches…" /></td></tr>
            </tbody>
        </table>
    </div>
</div>

@push('scripts')
<script>
    let liveClearedAt = null;
    let liveNewest = null;   // server time of the newest punch seen

    async function fetchLiveFeed() {
        try {
            const res = await fetch(App.routes.live, { headers: { Accept: 'application/json' } });
            if (!res.ok) return;
            const feed = await res.json();
            const data = feed.punches;
            if (!Array.isArray(data)) return;

            const pill = document.getElementById('liveStatusPill');
            pill.className = 'badge ' + (feed.listener_active ? 'badge-live' : 'badge-idle');
            pill.textContent = feed.mode === 'push'
                ? (feed.listener_active ? '● Terminal sending (push)' : '○ Terminal not checking in')
                : (feed.listener_active ? '● Listener active' : '○ Listener not running');

            const tbody = document.getElementById('realtimeBody');
            if (data.length && (!liveNewest || data[0].captured_at > liveNewest)) liveNewest = data[0].captured_at;
            const shown = liveClearedAt ? data.filter(p => p.captured_at > liveClearedAt) : data;
            if (shown.length === 0) {
                tbody.innerHTML = `<tr><td colspan="6" class="empty"><span class="empty-msg">${liveClearedAt
                    ? 'View cleared. New scans will appear here.'
                    : feed.listener_active
                        ? 'Waiting for finger scans…'
                        : feed.mode === 'push'
                            ? 'The terminal has not checked in. Check its Cloud Server setting and internet connection.'
                            : 'No live punches saved yet. Start the listener (php artisan zk:listen) to capture them.'}</span></td></tr>`;
                return;
            }
            tbody.innerHTML = shown.map((item, i) => `
                <tr>
                    <td class="muted-num">${i + 1}</td>
                    <td><strong>${escapeHtml(item.user_id)}</strong></td>
                    <td>${personCell(item.name || 'No name on device')}</td>
                    <td>${stateBadge(item.status)}</td>
                    <td>${methodLabel(item.method)}</td>
                    <td><code>${escapeHtml(item.time)}</code></td>
                </tr>`).join('');
        } catch (err) { /* try again on the next tick */ }
    }

    // Hides what is on screen now; scans captured afterwards still appear.
    // Uses the server's own time of the newest punch, so a browser clock that differs can't hide new scans.
    function clearLiveFeed() {
        liveClearedAt = liveNewest || '0';
        fetchLiveFeed();
    }

    fetchLiveFeed();
    setInterval(fetchLiveFeed, 2000);
</script>
@endpush
