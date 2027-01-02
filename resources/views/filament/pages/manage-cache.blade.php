<x-filament-panels::page>
    <div class="panel-stack" wire:poll.60s>
        <div class="panel-page-intro">
            <div class="panel-page-intro-text">
                <h2 class="panel-title">Cache &amp; optimization</h2>
                <p class="panel-subtle">Inspect cache state and run safe maintenance actions for the panel.</p>
            </div>
            <div class="panel-actions">
                <button type="button" wire:click="refreshStatus" class="btn btn-secondary">Refresh status</button>
            </div>
        </div>

        <x-panel-tabs :tabs="[
            'status' => ['label' => 'Cache status', 'description' => 'Current cache drivers, sizes and status', 'icon' => 'heroicon-o-circle-stack'],
            'actions' => ['label' => 'Clear & optimize', 'description' => 'Clear caches and rebuild optimization files', 'icon' => 'heroicon-o-bolt'],
        ]" :active="$tab">

        @if ($tab === 'status')
        <section class="panel-card panel-card--padded panel-stack">
            <div>
                <h3 class="panel-title">Cache status</h3>
                <p class="panel-subtle">Application cache, Laravel caches and PHP OPcache for the panel.</p>
            </div>
            <div class="panel-list">
                <div class="panel-list-row">
                    <span class="panel-subtle">Application cache store</span>
                    <span class="panel-mono">{{ $summary['cache_store'] ?? '-' }}</span>
                </div>
                <div class="panel-list-row">
                    <span class="panel-subtle">Config cached</span>
                    <span class="panel-badge {{ ($summary['config_cached'] ?? false) ? 'panel-badge--ok' : 'panel-badge--gray' }}">{{ ($summary['config_cached'] ?? false) ? 'Yes' : 'No' }}</span>
                </div>
                <div class="panel-list-row">
                    <span class="panel-subtle">Routes cached</span>
                    <span class="panel-badge {{ ($summary['routes_cached'] ?? false) ? 'panel-badge--ok' : 'panel-badge--gray' }}">{{ ($summary['routes_cached'] ?? false) ? 'Yes' : 'No' }}</span>
                </div>
                <div class="panel-list-row">
                    <span class="panel-subtle">Events cached</span>
                    <span class="panel-badge {{ ($summary['events_cached'] ?? false) ? 'panel-badge--ok' : 'panel-badge--gray' }}">{{ ($summary['events_cached'] ?? false) ? 'Yes' : 'No' }}</span>
                </div>
                <div class="panel-list-row">
                    <span class="panel-subtle">Compiled views</span>
                    <span class="panel-mono">{{ $summary['compiled_views'] ?? 0 }} files</span>
                </div>
                <div class="panel-list-row">
                    <span class="panel-subtle">PHP OPcache</span>
                    <span class="panel-badge {{ ($summary['opcache_enabled'] ?? false) ? 'panel-badge--ok' : 'panel-badge--gray' }}">{{ ($summary['opcache_enabled'] ?? false) ? 'Enabled' : 'Disabled' }}</span>
                </div>
                @if (! empty($summary['opcache_memory']))
                    <div class="panel-list-row">
                        <span class="panel-subtle">OPcache memory</span>
                        <span class="panel-mono">
                            {{ $summary['opcache_memory']['used_mb'] }} MB used / {{ $summary['opcache_memory']['total_mb'] }} MB
                            @if ($summary['opcache_memory']['hit_rate'] !== null)
                                · hit rate {{ $summary['opcache_memory']['hit_rate'] }}%
                            @endif
                        </span>
                    </div>
                @endif
            </div>
        </section>
        @else
        <div class="panel-grid-2">
            <section class="panel-card panel-card--padded panel-stack">
                <div>
                    <h3 class="panel-title">Clear caches</h3>
                    <p class="panel-subtle">Safe to run any time. Clearing config/routes temporarily removes the production cache until the next request or Optimize.</p>
                </div>
                <div class="panel-actions">
                    <button type="button" wire:click="clearApplicationCache" wire:loading.attr="disabled" class="btn btn-primary">Clear app cache</button>
                    <button type="button" wire:click="clearViews" wire:loading.attr="disabled" class="btn btn-secondary">Clear views</button>
                    <button type="button" wire:click="clearConfig" wire:loading.attr="disabled" class="btn btn-secondary">Clear config</button>
                    <button type="button" wire:click="clearRoutes" wire:loading.attr="disabled" class="btn btn-secondary">Clear routes</button>
                    <button type="button" wire:click="clearAll" wire:loading.attr="disabled" class="btn btn-secondary">Clear all</button>
                </div>
            </section>

            <section class="panel-card panel-card--padded panel-stack">
                <div>
                    <h3 class="panel-title">Optimize &amp; OPcache</h3>
                    <p class="panel-subtle">Rebuild config, route and view caches. Reset OPcache after deploying PHP changes.</p>
                </div>
                <div class="panel-actions">
                    <button type="button"
                            wire:click="optimize"
                            wire:confirm="Rebuild config, route and view caches now?"
                            wire:loading.attr="disabled"
                            class="btn btn-primary">
                        Rebuild caches
                    </button>
                    <button type="button" wire:click="resetOpcache" wire:loading.attr="disabled" class="btn btn-secondary">Reset OPcache</button>
                    <button type="button" wire:click="refreshStatus" class="btn btn-secondary">Refresh status</button>
                </div>
            </section>
        </div>
        @endif
        </x-panel-tabs>
    </div>
</x-filament-panels::page>
