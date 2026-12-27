<x-filament-panels::page>
    <div class="panel-stack" wire:poll.5s>
        @if (! $this->agentAvailable())
            <div class="panel-notice panel-notice--warning">
                <p class="panel-notice-title">Component installer helper is not installed</p>
                <p>
                    Install buttons need <code>/usr/local/bin/panel-setup</code>. Re-run
                    <code>deploy/install.sh</code> once on this server, then refresh this page.
                </p>
            </div>
        @endif

        <div class="panel-row panel-row--between">
            <div>
                <h2 class="panel-title">Server setup</h2>
                <p class="panel-subtle">
                    Status of the components this panel can use. Missing components can be installed without SSH;
                    the scheduler runs the install through the restricted <code>panel-setup</code> helper within a minute.
                </p>
            </div>
            <a href="{{ \App\Filament\Pages\Health::getUrl() }}" class="btn btn-secondary" wire:navigate>
                Server health
            </a>
        </div>

        <section class="panel-card panel-card--clip">
            <div class="panel-card-header">
                <h3 class="panel-title">System components</h3>
            </div>
            <div class="panel-table-wrap">
                <table class="panel-table">
                    <thead>
                        <tr>
                            <th>Component</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($this->components() as $row)
                            <tr wire:key="setup-{{ $row['component'] }}">
                                <td>
                                    <span class="panel-value">{{ $row['label'] }}</span>
                                    <p class="panel-subtle" style="margin: 0.25rem 0 0;">{{ $row['description'] }}</p>
                                </td>
                                <td>
                                    @if ($row['installed'])
                                        <span class="panel-badge panel-badge--ok">Installed</span>
                                    @elseif ($row['pending'] === 'running')
                                        <span class="panel-badge panel-badge--warn">Installing…</span>
                                    @elseif ($row['pending'] === 'requested')
                                        <span class="panel-badge panel-badge--gray">Queued</span>
                                    @elseif ($row['last_status'] === 'failed')
                                        <span class="panel-badge panel-badge--bad">Install failed</span>
                                    @else
                                        <span class="panel-badge panel-badge--gray">Not installed</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($row['installable'] && ! $row['installed'] && ! $row['pending'])
                                        @if ($row['component'] === 'mailu')
                                            <div class="panel-row" style="gap: 0.5rem; flex-wrap: wrap; align-items: flex-end;">
                                                <label style="display: flex; flex-direction: column; gap: 0.25rem; font-size: 0.75rem;">
                                                    Mail hostname
                                                    <input
                                                        type="text"
                                                        wire:model="mailHostname"
                                                        placeholder="mail.example.com"
                                                        autocomplete="off"
                                                        style="min-width: 13rem;"
                                                        class="fi-input block rounded-lg border-none bg-white px-2 py-1 text-sm text-gray-950 shadow-sm ring-1 ring-gray-950/10 dark:bg-white/5 dark:text-white dark:ring-white/20"
                                                    />
                                                </label>
                                                <label style="display: flex; flex-direction: column; gap: 0.25rem; font-size: 0.75rem;">
                                                    Mail domain
                                                    <input
                                                        type="text"
                                                        wire:model="mailDomain"
                                                        placeholder="example.com"
                                                        autocomplete="off"
                                                        style="min-width: 10rem;"
                                                        class="fi-input block rounded-lg border-none bg-white px-2 py-1 text-sm text-gray-950 shadow-sm ring-1 ring-gray-950/10 dark:bg-white/5 dark:text-white dark:ring-white/20"
                                                    />
                                                </label>
                                                <button
                                                    type="button"
                                                    wire:click="installMailu"
                                                    wire:loading.attr="disabled"
                                                    class="btn btn-primary btn--small"
                                                >
                                                    Install Mailu
                                                </button>
                                            </div>
                                            @error('mailHostname')
                                                <p class="panel-subtle" style="color: var(--color-danger, #dc2626);">{{ $message }}</p>
                                            @enderror
                                        @else
                                            <button
                                                type="button"
                                                wire:click="install('{{ $row['component'] }}')"
                                                wire:loading.attr="disabled"
                                                wire:confirm="Install {{ $row['label'] }} now? This runs in the background and may take a few minutes."
                                                class="btn btn-primary btn--small"
                                            >
                                                Install
                                            </button>
                                        @endif
                                    @elseif ($row['pending'])
                                        <span class="panel-subtle">The scheduler runs it within a minute.</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel-card panel-card--clip">
            <div class="panel-card-header">
                <h3 class="panel-title">Recent install jobs</h3>
            </div>
            <div class="panel-table-wrap">
                <table class="panel-table">
                    <thead>
                        <tr>
                            <th>When</th>
                            <th>Component</th>
                            <th>Status</th>
                            <th>Requested by</th>
                            <th>Output</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($this->recentInstalls() as $job)
                            <tr wire:key="setup-job-{{ $job->id }}">
                                <td>{{ $job->created_at?->timezone(config('app.timezone'))->format('Y-m-d H:i') }}</td>
                                <td>{{ $job->label() }}</td>
                                <td>
                                    <span @class([
                                        'panel-badge',
                                        'panel-badge--ok' => $job->status === 'success',
                                        'panel-badge--bad' => $job->status === 'failed',
                                        'panel-badge--gray' => in_array($job->status, ['requested', 'running'], true),
                                    ])>{{ $job->status }}</span>
                                </td>
                                <td>{{ $job->requested_by ?: '—' }}</td>
                                <td>
                                    @if (filled($job->output))
                                        <details>
                                            <summary class="panel-subtle">View output</summary>
                                            <pre class="panel-mono" style="white-space: pre-wrap; max-height: 18rem; overflow: auto; margin-top: 0.5rem;">{{ $job->output }}</pre>
                                        </details>
                                    @else
                                        <span class="panel-subtle">—</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="panel-table-empty">No component installs queued yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</x-filament-panels::page>
