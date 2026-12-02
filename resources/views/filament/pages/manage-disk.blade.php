<x-filament-panels::page>

    @php
        $human = static fn (int|float $bytes): string => \App\Services\DiskUsage::humanBytes($bytes);
        $disk = $snapshot['disk'];
        $inodes = $snapshot['inodes'];
    @endphp

    <div class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div>
                <h2 class="text-sm font-semibold text-gray-950 dark:text-white">Disk analysis</h2>
                <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                    @if ($snapshot['scanned_at'])
                        Last scan {{ \Illuminate\Support\Carbon::parse($snapshot['scanned_at'])->diffForHumans() }}.
                    @else
                        No detailed scan yet — cheap totals only.
                    @endif
                </p>
            </div>

            <div class="flex flex-wrap gap-2">
                <button type="button"
                        wire:click="refreshSnapshot"
                        class="rounded-lg border border-gray-950/10 px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-white/10 dark:text-gray-200 dark:hover:bg-white/5">
                    Refresh view
                </button>
                <button type="button"
                        wire:click="requestScan"
                        wire:loading.attr="disabled"
                        class="rounded-lg bg-primary-600 px-3 py-2 text-sm font-medium text-white hover:bg-primary-500 disabled:opacity-50">
                    Request rescan
                </button>
            </div>
        </div>

        @if (! $snapshot['scanned_at'])
            <div class="rounded-lg border border-warning-500/30 bg-warning-500/10 p-4 text-sm text-warning-700 dark:text-warning-400">
                Press <strong>Request rescan</strong>. The scheduler (CLI) scans the server within 5 minutes and fills in
                directory sizes, largest files and inode usage.
            </div>
        @endif

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Used</p>
                <p class="mt-2 text-2xl font-semibold {{ $disk['percent'] >= 85 ? 'text-danger-600 dark:text-danger-400' : 'text-gray-950 dark:text-white' }}">
                    {{ $disk['percent'] }}%
                </p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                    {{ $human($disk['used']) }} of {{ $human($disk['total']) }}
                </p>
            </div>

            <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Free</p>
                <p class="mt-2 text-2xl font-semibold text-gray-950 dark:text-white">
                    {{ $human($disk['free']) }}
                </p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Filesystem /</p>
            </div>

            <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Total</p>
                <p class="mt-2 text-2xl font-semibold text-gray-950 dark:text-white">
                    {{ $human($disk['total']) }}
                </p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Alert threshold 85%</p>
            </div>

            <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Inodes</p>
                <p class="mt-2 text-2xl font-semibold text-gray-950 dark:text-white">
                    {{ $inodes ? $inodes['percent'].'%' : '—' }}
                </p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                    {{ $inodes ? number_format($inodes['used']).' / '.number_format($inodes['total']) : 'not scanned' }}
                </p>
            </div>
        </div>

        @if ($snapshot['roots'] !== [])
            <section class="space-y-3 rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">Directory usage</h3>

                <div class="space-y-3">
                    @foreach ($snapshot['roots'] as $root)
                        <div>
                            <div class="flex items-center justify-between gap-3 text-sm">
                                <span class="font-mono text-gray-800 dark:text-gray-200">{{ $root['path'] }}</span>
                                <span class="text-gray-600 dark:text-gray-300">
                                    {{ $human($root['bytes']) }}
                                    <span class="text-xs text-gray-400">({{ $root['percent'] }}%)</span>
                                </span>
                            </div>
                            <div class="mt-1 h-2 overflow-hidden rounded-full bg-gray-100 dark:bg-white/10">
                                <div class="h-full rounded-full bg-primary-500"
                                     style="width: {{ min(100, max(0.5, $root['percent'])) }}%"></div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif

        <div class="grid gap-4 xl:grid-cols-2">
            <section class="space-y-3 rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">Largest directories</h3>

                @if ($snapshot['top_dirs'] === [])
                    <p class="text-sm text-gray-500 dark:text-gray-400">No scan data yet.</p>
                @else
                    <div class="divide-y divide-gray-950/5 dark:divide-white/10">
                        @foreach ($snapshot['top_dirs'] as $dir)
                            <div class="flex items-center justify-between gap-3 py-2 text-sm">
                                <span class="truncate font-mono text-gray-800 dark:text-gray-200">{{ $dir['path'] }}</span>
                                <span class="shrink-0 text-gray-600 dark:text-gray-300">{{ $human($dir['bytes']) }}</span>
                            </div>
                        @endforeach
                    </div>
                @endif
            </section>

            <section class="space-y-3 rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">Files larger than 25 MB</h3>

                @if ($snapshot['large_files'] === [])
                    <p class="text-sm text-gray-500 dark:text-gray-400">No large files found (or no scan yet).</p>
                @else
                    <div class="divide-y divide-gray-950/5 dark:divide-white/10">
                        @foreach ($snapshot['large_files'] as $file)
                            <div class="flex items-center justify-between gap-3 py-2 text-sm">
                                <span class="truncate font-mono text-gray-800 dark:text-gray-200" title="{{ $file['path'] }}">{{ $file['path'] }}</span>
                                <span class="shrink-0 text-gray-600 dark:text-gray-300">{{ $human($file['bytes']) }}</span>
                            </div>
                        @endforeach
                    </div>
                @endif
            </section>
        </div>

        @if (($snapshot['docker'] ?? []) !== [])
            <section class="space-y-3 rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">Docker</h3>

                <div class="divide-y divide-gray-950/5 dark:divide-white/10">
                    @foreach ($snapshot['docker'] as $row)
                        <div class="flex items-center justify-between gap-3 py-2 text-sm">
                            <span class="text-gray-800 dark:text-gray-200">{{ $row['type'] }}</span>
                            <span class="text-gray-600 dark:text-gray-300">
                                {{ $row['size'] }}
                                <span class="text-xs text-gray-400">reclaimable {{ $row['reclaimable'] }}</span>
                            </span>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif

        <section class="space-y-4 rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div>
                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">Cleanup</h3>
                <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                    Safe actions only. They do not touch site files, databases or Docker volumes.
                </p>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-gray-950/5 pt-4 dark:border-white/10">
                <div>
                    <p class="text-sm font-medium text-gray-950 dark:text-white">Laravel log</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">
                        <code>storage/logs/laravel.log</code> · {{ $human($logBytes) }}
                    </p>
                </div>
                <button type="button"
                        wire:click="clearLog"
                        wire:confirm="Truncate storage/logs/laravel.log?"
                        wire:loading.attr="disabled"
                        class="rounded-lg border border-danger-300 px-3 py-2 text-sm font-medium text-danger-700 hover:bg-danger-50 disabled:opacity-50 dark:border-danger-500/40 dark:text-danger-400 dark:hover:bg-danger-500/10">
                    Clear log
                </button>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-gray-950/5 pt-4 dark:border-white/10">
                <div>
                    <p class="text-sm font-medium text-gray-950 dark:text-white">Compiled views</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">Rebuilt automatically on the next request.</p>
                </div>
                <button type="button"
                        wire:click="clearViews"
                        wire:loading.attr="disabled"
                        class="rounded-lg border border-gray-950/10 px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50 dark:border-white/10 dark:text-gray-200 dark:hover:bg-white/5">
                    Clear views
                </button>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-gray-950/5 pt-4 dark:border-white/10">
                <div>
                    <p class="text-sm font-medium text-gray-950 dark:text-white">Application cache</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">Clears cached stats and queues a fresh disk scan.</p>
                </div>
                <button type="button"
                        wire:click="clearCache"
                        wire:confirm="Clear the application cache? Cached stats will be rebuilt."
                        wire:loading.attr="disabled"
                        class="rounded-lg border border-gray-950/10 px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50 dark:border-white/10 dark:text-gray-200 dark:hover:bg-white/5">
                    Clear cache
                </button>
            </div>
        </section>
    </div>
</x-filament-panels::page>
