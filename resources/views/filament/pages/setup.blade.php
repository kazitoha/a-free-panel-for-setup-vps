<x-filament-panels::page>
    <div class="panel-stack" wire:poll.5s>
        @if (! $this->agentAvailable())
            <div class="panel-notice panel-notice--warning">
                <p class="panel-notice-title">Component installer helper is not installed</p>
                <p>
                    Install buttons need <code>/usr/local/bin/panel-setup</code> and
                    <code>/usr/local/lib/panel/panel-install.sh</code>. Run
                    <code>sudo panel-deploy</code> (or <code>deploy/install.sh</code>) once on this
                    server, then refresh this page.
                </p>
            </div>
        @endif

        <div class="panel-page-intro">
            <div class="panel-page-intro-text">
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

        <x-panel-tabs :tabs="[
            'components' => ['label' => 'Components', 'description' => 'Server components and one-click installs', 'icon' => 'heroicon-o-cube'],
            'history' => ['label' => 'Recent installs', 'description' => 'Install jobs and their output', 'icon' => 'heroicon-o-clock'],
        ]" :active="$tab">

        @if ($tab === 'components')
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
                                    <p class="panel-subtle">{{ $row['description'] }}</p>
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
                                            <div class="panel-inline-fields">
                                                <label class="panel-field panel-field--host">
                                                    <span class="panel-label">Mail hostname</span>
                                                    <input
                                                        type="text"
                                                        wire:model="mailHostname"
                                                        placeholder="mail.example.com"
                                                        autocomplete="off"
                                                        class="panel-input"
                                                    />
                                                </label>
                                                <label class="panel-field">
                                                    <span class="panel-label">Mail domain</span>
                                                    <input
                                                        type="text"
                                                        wire:model="mailDomain"
                                                        placeholder="example.com"
                                                        autocomplete="off"
                                                        class="panel-input"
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
                                                <p class="panel-field-error">{{ $message }}</p>
                                            @enderror
                                            @error('mailDomain')
                                                <p class="panel-field-error">{{ $message }}</p>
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
        @else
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
                                            <pre class="panel-code-block panel-code-block--wrap panel-code-block--scroll">{{ $job->output }}</pre>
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
        @endif
        </x-panel-tabs>
    </div>
</x-filament-panels::page>
