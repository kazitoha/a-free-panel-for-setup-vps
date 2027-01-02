<x-filament-panels::page>
    @php
        $snapshot = $this->snapshot();
        $cron = $snapshot['cron'];
        $timers = $snapshot['timers'];
    @endphp

    <div class="panel-stack">
        <div class="panel-page-intro">
            <div class="panel-page-intro-text">
                <h2 class="panel-title">Host schedules (read-only)</h2>
                <p class="panel-subtle">
                    System cron files, crontabs and systemd timers. Refreshed every 10 minutes by the
                    <code>system:schedules</code> scheduler command.
                    @if ($snapshot['generated_at'])
                        Last refresh {{ \Illuminate\Support\Carbon::parse($snapshot['generated_at'])->timezone(config('app.timezone'))->diffForHumans() }}.
                    @else
                        No snapshot yet — wait for the next scheduler tick.
                    @endif
                </p>
            </div>
            <a href="{{ \App\Filament\Resources\ScheduledTasks\ScheduledTaskResource::getUrl() }}" class="btn btn-secondary" wire:navigate>
                Panel tasks
            </a>
        </div>

        @if (! $snapshot['helper'])
            <div class="panel-notice panel-notice--warning">
                <p class="panel-notice-title">Root crontab not available</p>
                <p>Install the restricted <code>panel-service</code> helper to include root's crontab in this view.</p>
            </div>
        @endif

        <x-panel-tabs :tabs="[
            'cron' => ['label' => 'Cron entries', 'description' => 'System cron files and schedules', 'icon' => 'heroicon-o-clock'],
            'timers' => ['label' => 'Systemd timers', 'description' => 'Enabled and active systemd timers', 'icon' => 'heroicon-o-arrow-path'],
            'root' => ['label' => 'Root crontab', 'description' => 'Root user scheduled entries', 'icon' => 'heroicon-o-user'],
        ]" :active="$tab">

        @if ($tab === 'cron')
        <section class="panel-card panel-card--clip">
            <div class="panel-card-header">
                <h3 class="panel-title">Cron entries ({{ count($cron) }})</h3>
            </div>
            <div class="panel-table-wrap">
                <table class="panel-table">
                    <thead>
                        <tr>
                            <th>Source</th>
                            <th>User</th>
                            <th>Schedule</th>
                            <th>Command</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($cron as $entry)
                            <tr>
                                <td><span class="panel-mono">{{ $entry['source'] }}</span></td>
                                <td>{{ $entry['user'] }}</td>
                                <td><span class="panel-mono">{{ $entry['schedule'] }}</span></td>
                                <td class="panel-truncate" title="{{ $entry['command'] }}">{{ \Illuminate\Support\Str::limit($entry['command'], 120) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="panel-table-empty">No cron entries readable (or no snapshot cached yet).</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
        @elseif ($tab === 'timers')
        <section class="panel-card panel-card--clip">
            <div class="panel-card-header">
                <h3 class="panel-title">systemd timers ({{ count($timers) }})</h3>
            </div>
            <div class="panel-table-wrap">
                <table class="panel-table">
                    <thead>
                        <tr>
                            <th>Timer</th>
                            <th>Activates</th>
                            <th>Next</th>
                            <th>Last</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($timers as $timer)
                            <tr>
                                <td><span class="panel-mono">{{ $timer['unit'] }}</span></td>
                                <td><span class="panel-mono">{{ $timer['activates'] }}</span></td>
                                <td>{{ $timer['next'] ?: '—' }}</td>
                                <td>{{ $timer['last'] ?: '—' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="panel-table-empty">No systemd timers found.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
        @else
            @if ($snapshot['root_crontab'] !== '')
                <section class="panel-card panel-card--padded panel-stack--tight">
                    <h3 class="panel-title">Root crontab (raw)</h3>
                    <pre class="panel-code-block panel-code-block--wrap">{{ $snapshot['root_crontab'] }}</pre>
                </section>
            @else
                <div class="panel-notice panel-notice--warning">Root crontab is not available.</div>
            @endif
        @endif
        </x-panel-tabs>
    </div>
</x-filament-panels::page>
