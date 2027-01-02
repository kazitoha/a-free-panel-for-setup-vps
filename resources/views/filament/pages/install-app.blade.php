<x-filament-panels::page>
    <div class="panel-stack" wire:poll.15s>
        <div class="panel-page-intro">
            <div class="panel-page-intro-text">
                <h2 class="panel-title">One-click app installer</h2>
                <p class="panel-subtle">Creates the domain, files, database, Caddy site and DNS records in one step. Installs run from the scheduler as www-data within a minute.</p>
            </div>
            <a href="{{ \App\Filament\Resources\Domains\DomainResource::getUrl() }}" class="btn btn-secondary" wire:navigate>Domains</a>
        </div>

        <section class="panel-card panel-card--padded panel-stack">
            <div>
                <h3 class="panel-title">New installation</h3>
                <p class="panel-subtle">Supported templates: {{ implode(', ', array_values(\App\Models\AppInstall::TEMPLATES)) }}. Node.js apps get a managed systemd service; Ghost expects Ghost on port 2368.</p>
            </div>
            <form wire:submit="install" class="panel-form-grid">
                <label class="panel-field">
                    <span class="panel-label">Template</span>
                    <select wire:model.live="template" class="panel-input">
                        @foreach (\App\Models\AppInstall::TEMPLATES as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('template') <span class="panel-text-danger">{{ $message }}</span> @enderror
                </label>
                <label class="panel-field">
                    <span class="panel-label">Domain</span>
                    <input type="text" wire:model="domain" class="panel-input" placeholder="example.com">
                    @error('domain') <span class="panel-text-danger">{{ $message }}</span> @enderror
                </label>
                @if (in_array($template, ['laravel', 'wordpress'], true))
                    <label class="panel-field">
                        <span class="panel-label">PHP version</span>
                        <input type="text" wire:model="phpVersion" class="panel-input" placeholder="8.4">
                    </label>
                @endif
                @if ($template === 'node')
                    <label class="panel-field">
                        <span class="panel-label">Node port (127.0.0.1)</span>
                        <input type="number" min="1024" max="65535" wire:model="nodePort" class="panel-input">
                    </label>
                @endif
                <div class="panel-actions">
                    <label class="panel-checkbox">
                        <input type="checkbox" wire:model="createDns">
                        Create DNS zone
                    </label>
                    @if (in_array($template, ['laravel', 'wordpress'], true))
                        <label class="panel-checkbox">
                            <input type="checkbox" wire:model="createDatabase">
                            Create database
                        </label>
                    @endif
                </div>
                <div class="panel-actions">
                    <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Queue install</button>
                </div>
            </form>
        </section>

        <section class="panel-card panel-card--clip">
            <div class="panel-card-header">
                <h3 class="panel-title">Recent installs</h3>
            </div>
            <div class="panel-table-wrap">
                <table class="panel-table">
                    <thead>
                        <tr><th>Template</th><th>Domain</th><th>Status</th><th>Message</th><th>When</th></tr>
                    </thead>
                    <tbody>
                        @forelse ($this->recentInstalls() as $install)
                            <tr wire:key="app-install-{{ $install->getKey() }}">
                                <td><strong>{{ \App\Models\AppInstall::TEMPLATES[$install->template] ?? $install->template }}</strong></td>
                                <td class="panel-mono">{{ $install->domain }}</td>
                                <td>
                                    <span @class([
                                        'panel-badge',
                                        'panel-badge--ok' => $install->status === 'success',
                                        'panel-badge--warn' => in_array($install->status, ['requested', 'running'], true),
                                        'panel-badge--danger' => $install->status === 'failed',
                                    ])>{{ $install->status }}</span>
                                </td>
                                <td>{{ $install->message ?: '—' }}</td>
                                <td>{{ $install->created_at?->diffForHumans() }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="panel-table-empty">No app installs yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</x-filament-panels::page>
