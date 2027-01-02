<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Service status · {{ config('app.name') }}</title>
    <style>
        :root { color-scheme: light dark; }
        body { margin: 0; font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; background: #f2f4f7; color: #1f2d3d; }
        main { max-width: 880px; margin: 0 auto; padding: 32px 18px 48px; }
        h1 { font-size: 22px; margin: 0 0 6px; }
        p.sub { margin: 0 0 24px; color: #5f6b7d; font-size: 14px; }
        .card { background: #fff; border: 1px solid #e5e8ee; border-radius: 8px; padding: 18px; margin-bottom: 16px; }
        table { width: 100%; border-collapse: collapse; font-size: 14px; }
        th, td { text-align: left; padding: 10px 6px; border-bottom: 1px solid #edf0f4; }
        th { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: #5f6b7d; }
        .badge { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 12px; font-weight: 600; }
        .ok { background: #ecfdf3; color: #16803c; }
        .bad { background: #fef2f2; color: #b91c1c; }
        .warn { background: #fff7e6; color: #b45309; }
        .muted { color: #5f6b7d; font-size: 13px; }
        @media (prefers-color-scheme: dark) {
            body { background: #0e1318; color: #e5e8ee; }
            .card { background: #161c24; border-color: #27313d; }
            th, td { border-color: #222b36; }
            p.sub, th, .muted { color: #9aa7b8; }
            .ok { background: rgba(43,181,72,.14); color: #5ccf73; }
            .bad { background: rgba(220,38,38,.18); color: #fca5a5; }
            .warn { background: rgba(245,158,11,.16); color: #fcd34d; }
        }
    </style>
</head>
<body>
<main>
    <h1>Service status</h1>
    <p class="sub">Live status updated by {{ config('app.name') }} · Last check: {{ $checkedAt?->diffForHumans() ?? 'never' }}</p>

    <div class="card">
        <h2 style="font-size:15px;margin:0 0 12px">Sites</h2>
        <table>
            <thead><tr><th>Site</th><th>Status</th><th>Last check</th></tr></thead>
            <tbody>
                @forelse ($sites as $site)
                    <tr>
                        <td>{{ $site->name }}</td>
                        <td>
                            @if ($site->last_check_ok === null)
                                <span class="badge warn">pending</span>
                            @elseif ($site->last_check_ok)
                                <span class="badge ok">operational</span>
                            @else
                                <span class="badge bad">down</span>
                            @endif
                        </td>
                        <td class="muted">{{ $site->last_checked_at?->diffForHumans() ?? '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="3" class="muted">No monitored sites.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="card">
        <h2 style="font-size:15px;margin:0 0 12px">Open incidents</h2>
        <table>
            <thead><tr><th>Incident</th><th>Severity</th><th>Started</th></tr></thead>
            <tbody>
                @forelse ($incidents as $incident)
                    <tr>
                        <td>{{ $incident->title }}</td>
                        <td><span class="badge {{ $incident->severity === 'critical' ? 'bad' : 'warn' }}">{{ $incident->severity }}</span></td>
                        <td class="muted">{{ $incident->started_at?->diffForHumans() }}</td>
                    </tr>
                @empty
                    <tr><td colspan="3" class="muted">No open incidents.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</main>
</body>
</html>
