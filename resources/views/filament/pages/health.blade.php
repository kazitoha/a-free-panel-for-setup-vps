<x-filament-panels::page>
    @php
        $human = static fn (int|float $bytes): string => \App\Services\Monitoring\DiskUsage::humanBytes($bytes);
        $disk = $snapshot['disk'];
        $inodes = $snapshot['inodes'];
        $load = $stats['load'] ?? [0, 0, 0];
        $cores = $stats['cpu_cores'] ?? 1;
        $memory = $stats['memory'] ?? ['used' => 0, 'total' => 0, 'percent' => 0];
        $services = $stats['services'] ?? [];
        $down = array_keys(array_filter($services, fn (string $state): bool => $state !== 'active'));
        $diskPercent = (float) ($stats['disk']['percent'] ?? $disk['percent']);
        $tabs = [
            'overview' => ['label' => 'Overview', 'description' => 'CPU, memory, disk and services at a glance', 'icon' => 'heroicon-o-chart-pie'],
            'disk' => ['label' => 'Disk', 'description' => 'Storage usage, largest directories and cleanup', 'icon' => 'heroicon-o-circle-stack'],
            'services' => ['label' => 'Services', 'description' => 'Systemd service status and controls', 'icon' => 'heroicon-o-cog-6-tooth'],
        ];
    @endphp

    <div class="panel-stack">
        <div class="panel-page-intro">
            <div class="panel-page-intro-text">
                <h2 class="panel-title">Server health</h2>
                <p class="panel-subtle">CPU, memory, disk, services and cleanup actions for this server.</p>
            </div>
        </div>

        <x-panel-tabs :tabs="$tabs" :active="$tab">

        @if ($tab === 'overview')
            <div class="panel-card panel-card--padded panel-row">
                <div>
                    <p class="panel-text">
                        Load, memory, disk and services in one place. Details stay behind a tab until you need them.
                    </p>
                </div>

                <div class="panel-actions">
                    @if (auth()->user()?->isAdmin())
                        <a href="{{ \App\Filament\Pages\ManageDatabases::getUrl(['tab' => 'health']) }}" class="btn btn-secondary" wire:navigate>
                            Database
                        </a>
                    @endif
                    <button type="button" wire:click="refreshSnapshot" class="btn btn-secondary">
                        Refresh view
                    </button>
                </div>
            </div>

            <div class="panel-stat-grid">
                <div class="panel-card panel-card--padded">
                    <p class="panel-stat-label">CPU load</p>
                    <p class="panel-stat-value">{{ number_format((float) $load[0], 2) }}</p>
                    <p class="panel-stat-meta">
                        5m {{ number_format((float) $load[1], 2) }} · 15m {{ number_format((float) $load[2], 2) }} · {{ $cores }} cores
                    </p>
                </div>

                <div class="panel-card panel-card--padded">
                    <p class="panel-stat-label">Memory</p>
                    <p class="panel-stat-value">{{ $memory['percent'] }}%</p>
                    <p class="panel-stat-meta">
                        {{ $human($memory['used'] * 1024) }} / {{ $human($memory['total'] * 1024) }}
                    </p>
                    <div class="panel-progress">
                        <div @class([
                            'panel-progress-bar',
                            'panel-progress-bar--warning' => $memory['percent'] >= 75 && $memory['percent'] < 90,
                            'panel-progress-bar--danger' => $memory['percent'] >= 90,
                        ]) style="width: {{ min(100, max(0.5, $memory['percent'])) }}%"></div>
                    </div>
                </div>

                <div class="panel-card panel-card--padded">
                    <p class="panel-stat-label">Disk</p>
                    <p class="panel-stat-value {{ $diskPercent >= 85 ? 'panel-stat-value--danger' : '' }}">
                        {{ $diskPercent }}%
                    </p>
                    <p class="panel-stat-meta">
                        {{ $human($stats['disk']['used'] ?? $disk['used']) }} / {{ $human($stats['disk']['total'] ?? $disk['total']) }}
                    </p>
                    <div class="panel-progress">
                        <div @class([
                            'panel-progress-bar',
                            'panel-progress-bar--warning' => $diskPercent >= 80 && $diskPercent < 90,
                            'panel-progress-bar--danger' => $diskPercent >= 90,
                        ]) style="width: {{ min(100, max(0.5, $diskPercent)) }}%"></div>
                    </div>
                </div>

                <div class="panel-card panel-card--padded">
                    <p class="panel-stat-label">Services</p>
                    <p class="panel-stat-value {{ $down !== [] ? 'panel-stat-value--danger' : '' }}">
                        {{ $down === [] ? 'All up' : count($down).' down' }}
                    </p>
                    <p class="panel-stat-meta">
                        {{ $down === [] ? implode(' · ', array_keys($services)) : implode(', ', $down) }}
                    </p>
                </div>
            </div>

            <div class="panel-grid-2">
                <section class="panel-card panel-card--padded panel-stack--tight">
                    <div class="panel-row">
                        <h3 class="panel-title">Services</h3>
                        <button type="button" class="btn btn-secondary" wire:click="setTab('services')">
                            View all
                        </button>
                    </div>
                    <div class="panel-list">
                        @foreach ($services as $name => $state)
                            <div class="panel-list-row">
                                <span class="panel-mono">{{ $name }}</span>
                                <span @class([
                                    'panel-badge',
                                    'panel-badge--ok' => $state === 'active',
                                    'panel-badge--bad' => $state !== 'active' && $state !== 'unknown',
                                    'panel-badge--gray' => $state === 'unknown',
                                ])>{{ $state }}</span>
                            </div>
                        @endforeach
                    </div>
                </section>

                <section class="panel-card panel-card--padded panel-stack--tight">
                    <h3 class="panel-title">Server</h3>
                    <div class="panel-list">
                        <div class="panel-list-row">
                            <span class="panel-subtle">Uptime</span>
                            <span class="panel-value">{{ $stats['uptime'] ?? '—' }}</span>
                        </div>
                        <div class="panel-list-row">
                            <span class="panel-subtle">PHP</span>
                            <span class="panel-value">{{ $stats['php_version'] ?? '—' }}</span>
                        </div>
                        <div class="panel-list-row">
                            <span class="panel-subtle">Inodes</span>
                            <span class="panel-value">
                                {{ $inodes ? $inodes['percent'].'%' : 'not scanned' }}
                            </span>
                        </div>
                        <div class="panel-list-row">
                            <span class="panel-subtle">Last disk scan</span>
                            <span class="panel-value">
                                {{ $snapshot['scanned_at'] ? \Illuminate\Support\Carbon::parse($snapshot['scanned_at'])->diffForHumans() : 'never' }}
                            </span>
                        </div>
                    </div>
                </section>
            </div>
        @elseif ($tab === 'disk')
            <div class="panel-card panel-card--padded panel-row">
                <div>
                    <h2 class="panel-title">Disk analysis</h2>
                    <p class="panel-text">
                        @if ($snapshot['scanned_at'])
                            Last scan {{ \Illuminate\Support\Carbon::parse($snapshot['scanned_at'])->diffForHumans() }}.
                        @else
                            No detailed scan yet — cheap totals only.
                        @endif
                    </p>
                </div>

                <div class="panel-actions">
                    <button type="button" wire:click="refreshSnapshot" class="btn btn-secondary">
                        Refresh view
                    </button>
                    <button type="button"
                            wire:click="requestScan"
                            wire:loading.attr="disabled"
                            class="btn btn-primary">
                        Request rescan
                    </button>
                </div>
            </div>

            @if (! $snapshot['scanned_at'])
                <div class="panel-notice panel-notice--warning">
                    Press <strong>Request rescan</strong>. The scheduler (CLI) scans the server within 5 minutes and fills in
                    directory sizes, largest files and inode usage.
                </div>
            @endif

            <div class="panel-stat-grid">
                <div class="panel-card panel-card--padded">
                    <p class="panel-stat-label">Used</p>
                    <p class="panel-stat-value {{ $disk['percent'] >= 85 ? 'panel-stat-value--danger' : '' }}">
                        {{ $disk['percent'] }}%
                    </p>
                    <p class="panel-stat-meta">
                        {{ $human($disk['used']) }} of {{ $human($disk['total']) }}
                    </p>
                </div>

                <div class="panel-card panel-card--padded">
                    <p class="panel-stat-label">Free</p>
                    <p class="panel-stat-value">
                        {{ $human($disk['free']) }}
                    </p>
                    <p class="panel-stat-meta">Filesystem /</p>
                </div>

                <div class="panel-card panel-card--padded">
                    <p class="panel-stat-label">Total</p>
                    <p class="panel-stat-value">
                        {{ $human($disk['total']) }}
                    </p>
                    <p class="panel-stat-meta">Alert threshold 85%</p>
                </div>

                <div class="panel-card panel-card--padded">
                    <p class="panel-stat-label">Inodes</p>
                    <p class="panel-stat-value">
                        {{ $inodes ? $inodes['percent'].'%' : '—' }}
                    </p>
                    <p class="panel-stat-meta">
                        {{ $inodes ? number_format($inodes['used']).' / '.number_format($inodes['total']) : 'not scanned' }}
                    </p>
                </div>
            </div>

            @if ($snapshot['roots'] !== [])
                <section class="panel-card panel-card--padded panel-stack--tight">
                    <h3 class="panel-title">Directory usage</h3>

                    <div class="panel-stack--tight">
                        @foreach ($snapshot['roots'] as $root)
                            <div>
                                <div class="panel-line">
                                    <span class="panel-mono">{{ $root['path'] }}</span>
                                    <span class="panel-value">
                                        {{ $human($root['bytes']) }}
                                        <span class="panel-dim">({{ $root['percent'] }}%)</span>
                                    </span>
                                </div>
                                <div class="panel-progress">
                                    <div class="panel-progress-bar"
                                         style="width: {{ min(100, max(0.5, $root['percent'])) }}%"></div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif

            <div class="panel-grid-2">
                <section class="panel-card panel-card--padded panel-stack--tight">
                    <h3 class="panel-title">Largest directories</h3>

                    @if ($snapshot['top_dirs'] === [])
                        <p class="panel-subtle">No scan data yet.</p>
                    @else
                        <div class="panel-list">
                            @foreach ($snapshot['top_dirs'] as $dir)
                                <div class="panel-list-row">
                                    <span class="panel-mono panel-truncate">{{ $dir['path'] }}</span>
                                    <span class="panel-value">{{ $human($dir['bytes']) }}</span>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </section>

                <section class="panel-card panel-card--padded panel-stack--tight">
                    <h3 class="panel-title">Files larger than 25 MB</h3>

                    @if ($snapshot['large_files'] === [])
                        <p class="panel-subtle">No large files found (or no scan yet).</p>
                    @else
                        <div class="panel-list">
                            @foreach ($snapshot['large_files'] as $file)
                                <div class="panel-list-row">
                                    <span class="panel-mono panel-truncate" title="{{ $file['path'] }}">{{ $file['path'] }}</span>
                                    <span class="panel-value">{{ $human($file['bytes']) }}</span>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </section>
            </div>

            @if (($snapshot['docker'] ?? []) !== [])
                <section class="panel-card panel-card--padded panel-stack--tight">
                    <h3 class="panel-title">Docker</h3>

                    <div class="panel-list">
                        @foreach ($snapshot['docker'] as $row)
                            <div class="panel-list-row">
                                <span class="panel-mono">{{ $row['type'] }}</span>
                                <span class="panel-value">
                                    {{ $row['size'] }}
                                    <span class="panel-dim">reclaimable {{ $row['reclaimable'] }}</span>
                                </span>
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif

            @if (auth()->user()?->isAdmin())
            <section class="panel-card panel-card--padded panel-stack">
                <div>
                    <h3 class="panel-title">Cleanup</h3>
                    <p class="panel-text">
                        Safe actions only. They do not touch site files, databases or Docker volumes.
                    </p>
                </div>

                <div class="panel-row panel-row--divided">
                    <div>
                        <p class="panel-label">Laravel log</p>
                        <p class="panel-subtle">
                            <code>storage/logs/laravel.log</code> · {{ $human($logBytes) }}
                        </p>
                    </div>
                    <button type="button"
                            wire:click="clearLog"
                            wire:confirm="Truncate storage/logs/laravel.log?"
                            wire:loading.attr="disabled"
                            class="btn btn-danger">
                        Clear log
                    </button>
                </div>

                <div class="panel-row panel-row--divided">
                    <div>
                        <p class="panel-label">Compiled views</p>
                        <p class="panel-subtle">Rebuilt automatically on the next request.</p>
                    </div>
                    <button type="button"
                            wire:click="clearViews"
                            wire:loading.attr="disabled"
                            class="btn btn-secondary">
                        Clear views
                    </button>
                </div>

                <div class="panel-row panel-row--divided">
                    <div>
                        <p class="panel-label">Application cache</p>
                        <p class="panel-subtle">Clears cached stats and queues a fresh disk scan.</p>
                    </div>
                    <button type="button"
                            wire:click="clearCache"
                            wire:confirm="Clear the application cache? Cached stats will be rebuilt."
                            wire:loading.attr="disabled"
                            class="btn btn-secondary">
                        Clear cache
                    </button>
                </div>
            </section>
            @endif
        @else
            <section class="panel-card panel-card--padded panel-stack--tight">
                <h3 class="panel-title">Services</h3>
                <p class="panel-text">
                    Read from the scheduler's cache every 15 minutes. Run <code>systemctl status</code> on the server for live detail.
                </p>

                <div class="panel-list">
                    @foreach ($services as $name => $state)
                        <div class="panel-list-row">
                            <span class="panel-mono">{{ $name }}</span>
                            <span @class([
                                'panel-badge',
                                'panel-badge--ok' => $state === 'active',
                                'panel-badge--bad' => $state !== 'active' && $state !== 'unknown',
                                'panel-badge--gray' => $state === 'unknown',
                            ])>{{ $state }}</span>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif
        </x-panel-tabs>
    </div>
</x-filament-panels::page>
