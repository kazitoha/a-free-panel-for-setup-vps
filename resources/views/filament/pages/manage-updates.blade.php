<x-filament-panels::page>
    @php
        $panelUpdate = $this->panelUpdateInfo();
        $activeRun = $panelUpdate['active'];
        $latestRun = $panelUpdate['latest'];
        $remote = $panelUpdate['remote'];
    @endphp

    <div class="panel-stack" wire:poll.15s>
        <div class="panel-page-intro">
            <div class="panel-page-intro-text">
                <h2 class="panel-title">Updates</h2>
                <p class="panel-subtle">Update the panel itself from GitHub or upgrade system and PHP packages through the scheduler.</p>
            </div>
        </div>

        <x-panel-tabs :tabs="[
            'panel' => ['label' => 'Panel update', 'description' => 'Update the panel code and assets', 'icon' => 'heroicon-o-arrow-path'],
            'packages' => ['label' => 'Packages', 'description' => 'System and PHP package updates', 'icon' => 'heroicon-o-squares-2x2'],
            'history' => ['label' => 'History', 'description' => 'Previous update runs and results', 'icon' => 'heroicon-o-clock'],
        ]" :active="$tab">

        @if ($tab === 'panel')
        <section class="panel-card panel-card--padded panel-stack--tight">
            <div class="panel-row">
                <div>
                    <h2 class="panel-title">Panel update</h2>
                    <p class="panel-subtle">
                        Pull the latest commit from GitHub ({{ $panelUpdate['repo'] }} · {{ $panelUpdate['branch'] }}) and
                        rebuild the panel safely. Only admins can run this.
                    </p>
                </div>
                <div class="panel-actions">
                    @if ($activeRun)
                        <span class="panel-badge panel-badge--warn">{{ $this->panelRunStatusLabel($activeRun) }}</span>
                    @elseif ($panelUpdate['update_available'])
                        <span class="panel-badge panel-badge--warn">Update available</span>
                    @elseif ($remote)
                        <span class="panel-badge panel-badge--ok">Up to date</span>
                    @else
                        <span class="panel-badge panel-badge--gray">Not checked</span>
                    @endif
                </div>
            </div>

            <div class="panel-list">
                <div class="panel-list-row">
                    <span class="panel-label">Current version</span>
                    <span class="panel-value panel-mono">{{ $panelUpdate['current_short'] ?? 'unknown' }} · {{ $panelUpdate['branch'] }}</span>
                </div>
                <div class="panel-list-row">
                    <span class="panel-label">Latest on GitHub</span>
                    <span class="panel-value">
                        @if ($remote)
                            <span class="panel-mono">{{ $remote['short'] }}</span>
                            @if (! empty($remote['message']))
                                · {{ $remote['message'] }}
                            @endif
                        @else
                            Not checked yet
                        @endif
                    </span>
                </div>
            </div>

            @if ($panelUpdate['check_error'])
                <div class="panel-notice panel-notice--warning" role="status">
                    <p class="panel-notice-title">Update check failed</p>
                    <p>{{ $panelUpdate['check_error'] }}</p>
                </div>
            @endif

            @if (! $panelUpdate['agent_available'])
                <div class="panel-notice panel-notice--warning" role="status">
                    <p class="panel-notice-title">panel-update helper is not installed</p>
                    <p>
                        The Update panel button needs the restricted <code>panel-update</code> helper and its sudoers rule.
                        Re-run the installer or install <code>deploy/panel-update</code> on this server.
                    </p>
                </div>
            @endif

            @if ($activeRun)
                <div class="panel-notice panel-notice--info" role="status">
                    <p class="panel-notice-title">Update in progress</p>
                    <p>
                        {{ $activeRun->status === 'requested' ? 'Queued — the scheduler starts within a minute.' : $this->panelStepLabel($activeRun->current_step).'…' }}
                    </p>
                </div>

                @if ($activeRun->output)
                    <pre class="panel-code-block panel-code-block--wrap panel-code-block--scroll">{{ \Illuminate\Support\Str::limit($activeRun->output, 4000) }}</pre>
                @endif
            @elseif ($latestRun)
                <div class="panel-notice {{ $latestRun->status === 'failed' ? 'panel-notice--danger' : 'panel-notice--success' }}" role="status">
                    <p class="panel-notice-title">
                        {{ $latestRun->status === 'failed' ? 'Last panel update failed' : 'Last panel update' }}
                        @if ($latestRun->status === 'success' && $latestRun->message)
                            — {{ $latestRun->message }}
                        @endif
                    </p>
                    @if ($latestRun->status === 'failed' && $latestRun->message)
                        <p>{{ $latestRun->message }}</p>
                    @endif
                    <p class="panel-subtle">
                        {{ $latestRun->shortFrom() ?? '—' }} → {{ $latestRun->shortTo() ?? '—' }}
                        · requested by {{ $latestRun->requested_by ?? 'admin' }}
                        @if ($latestRun->finished_at)
                            · finished {{ $latestRun->finished_at->diffForHumans() }}
                        @endif
                    </p>
                </div>

                @if ($latestRun->output)
                    <details>
                        <summary class="panel-link">Show last update log</summary>
                        <pre class="panel-code-block panel-code-block--wrap panel-code-block--scroll">{{ \Illuminate\Support\Str::limit($latestRun->output, 6000) }}</pre>
                    </details>
                @endif
            @endif

            <div class="panel-actions">
                <button type="button"
                        wire:click="checkPanelUpdate"
                        wire:loading.attr="disabled"
                        class="btn btn-secondary">
                    Check for updates
                </button>
                <button type="button"
                        wire:click="requestPanelUpdate"
                        wire:confirm="Update the panel from GitHub? A database backup is taken first, then files are replaced, Composer/npm run, migrations execute, caches rebuild and PHP-FPM reloads. Any failure rolls the update back."
                        wire:loading.attr="disabled"
                        @disabled($activeRun !== null || ! $panelUpdate['agent_available'])
                        class="btn btn-primary">
                    Update panel now
                </button>
            </div>

            <p class="panel-subtle">
                Safe sequence: database backup → GitHub pull → <code>composer install</code> → <code>npm ci && npm run build</code> →
                <code>php artisan migrate</code> → Filament assets/caches → PHP-FPM reload. On any error the files (and database if
                migrations started) are rolled back automatically, and the log stays visible above.
            </p>

            @if ($panelUpdate['history']->count() > 1)
                <div class="panel-list">
                    @foreach ($panelUpdate['history']->slice(1) as $run)
                        <div class="panel-list-row" wire:key="panel-update-run-{{ $run->getKey() }}">
                            <div class="fm-grow">
                                <p class="panel-text">{{ $run->message ?: $this->panelStepLabel($run->current_step) }}</p>
                                <p class="panel-subtle">
                                    {{ $run->shortFrom() ?? '—' }} → {{ $run->shortTo() ?? '—' }}
                                    · {{ $run->requested_by ?? 'admin' }}
                                    · {{ $run->created_at?->diffForHumans() }}
                                </p>
                            </div>
                            <span class="panel-badge {{ $this->panelRunBadgeClass($run) }}">
                                {{ $this->panelRunStatusLabel($run) }}
                            </span>
                        </div>
                    @endforeach
                </div>
            @endif
        </section>
        @else
        <div>{{ $this->content }}</div>
        @endif
        </x-panel-tabs>
    </div>
</x-filament-panels::page>
