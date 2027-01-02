<x-filament-panels::page>
    @php
        $services = $this->services();
        $actions = $this->recentActions();
        $agent = $this->agentAvailable();
    @endphp

    <div class="panel-stack">
        <div class="panel-page-intro">
            <div class="panel-page-intro-text">
                <h2 class="panel-title">Service control</h2>
                <p class="panel-subtle">
                    Reload/restart requests are queued and executed by the CLI scheduler through the restricted
                    <code>panel-service</code> helper. Status comes from the 5-minute server check.
                </p>
            </div>
            <a href="{{ \App\Filament\Pages\Health::getUrl(['tab' => 'services']) }}" class="btn btn-secondary" wire:navigate>
                Health details
            </a>
        </div>

        @if (! $agent)
            <div class="panel-notice panel-notice--warning">
                <p class="panel-notice-title">panel-service helper is not installed</p>
                <p>Requests will be queued but the scheduler cannot apply them until <code>/usr/local/bin/panel-service</code> and its sudoers rule are installed.</p>
            </div>
        @endif

        <x-panel-tabs :tabs="[
            'services' => ['label' => 'Services', 'description' => 'Running systemd services and actions', 'icon' => 'heroicon-o-cog-6-tooth'],
            'history' => ['label' => 'Recent actions', 'description' => 'Queued service actions and results', 'icon' => 'heroicon-o-clock'],
        ]" :active="$tab">

        @if ($tab === 'services')
        <section class="panel-card panel-card--clip">
            <div class="panel-card-header">
                <h3 class="panel-title">Services</h3>
            </div>
            <div class="panel-table-wrap">
                <table class="panel-table">
                    <thead>
                        <tr>
                            <th>Service</th>
                            <th>State</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($services as $name => $state)
                            <tr wire:key="svc-{{ $name }}">
                                <td><span class="panel-mono">{{ $name }}</span></td>
                                <td>
                                    <span @class([
                                        'panel-badge',
                                        'panel-badge--ok' => $state === 'active',
                                        'panel-badge--bad' => $state !== 'active' && $state !== 'unknown',
                                        'panel-badge--gray' => $state === 'unknown',
                                    ])>{{ $state }}</span>
                                </td>
                                <td>
                                    <div class="panel-actions">
                                        <button type="button"
                                                wire:click="requestAction('{{ $name }}', 'reload')"
                                                wire:confirm="Reload {{ $name }} now?"
                                                wire:loading.attr="disabled"
                                                class="btn btn-secondary btn--small">
                                            Reload
                                        </button>
                                        <button type="button"
                                                wire:click="requestAction('{{ $name }}', 'restart')"
                                                wire:confirm="Restart {{ $name }} now? Connections will drop briefly."
                                                wire:loading.attr="disabled"
                                                class="btn btn-danger btn--small">
                                            Restart
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="panel-table-empty">No cached service status yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
        @else
        <section class="panel-card panel-card--clip">
            <div class="panel-card-header">
                <h3 class="panel-title">Recent service actions</h3>
            </div>
            <div class="panel-table-wrap">
                <table class="panel-table">
                    <thead>
                        <tr>
                            <th>When</th>
                            <th>Action</th>
                            <th>Status</th>
                            <th>Requested by</th>
                            <th>Message</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($actions as $action)
                            <tr wire:key="sa-{{ $action->id }}">
                                <td>{{ $action->created_at?->timezone(config('app.timezone'))->format('Y-m-d H:i') }}</td>
                                <td>{{ $action->label() }}</td>
                                <td>
                                    <span @class([
                                        'panel-badge',
                                        'panel-badge--ok' => $action->status === 'success',
                                        'panel-badge--bad' => $action->status === 'failed',
                                        'panel-badge--gray' => in_array($action->status, ['requested', 'running'], true),
                                    ])>{{ $action->status }}</span>
                                </td>
                                <td>{{ $action->requested_by ?: '—' }}</td>
                                <td class="panel-truncate" title="{{ $action->message }}">{{ \Illuminate\Support\Str::limit((string) $action->message, 100) ?: '—' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="panel-table-empty">No service actions yet.</td>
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
