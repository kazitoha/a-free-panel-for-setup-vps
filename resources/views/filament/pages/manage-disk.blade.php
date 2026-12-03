<x-filament-panels::page>

    @php
        $human = static fn (int|float $bytes): string => \App\Services\DiskUsage::humanBytes($bytes);
        $disk = $snapshot['disk'];
        $inodes = $snapshot['inodes'];
    @endphp

    <div class="panel-stack">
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
    </div>
</x-filament-panels::page>
