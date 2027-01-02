<x-filament-panels::page>
    <div class="panel-stack">
        <div class="panel-page-intro">
            <div class="panel-page-intro-text">
                <h2 class="panel-title">Client accounts</h2>
                <p class="panel-subtle">Group domains under a client with per-client limits. A user with the Client role can sign in and manage only their own domains.</p>
            </div>
        </div>

        @if ($error)
            <div class="panel-notice panel-notice--danger">
                <p class="panel-notice-title">Client error</p>
                <p>{{ $error }}</p>
            </div>
        @endif

        <section class="panel-card panel-card--padded panel-stack">
            <div class="panel-row panel-row--between">
                <div>
                    <h3 class="panel-title">{{ $editingId ? 'Edit client' : 'Create client' }}</h3>
                    <p class="panel-subtle">Leave a limit blank or 0 for unlimited.</p>
                </div>
                @if ($editingId)
                    <button type="button" wire:click="cancel" class="btn btn-secondary btn--small">Cancel edit</button>
                @endif
            </div>
            <form wire:submit="save" class="panel-form-grid">
                <label class="panel-field">
                    <span class="panel-label">Name</span>
                    <input type="text" wire:model="form.name" class="panel-input" placeholder="Client name">
                    @error('form.name') <span class="panel-text-danger">{{ $message }}</span> @enderror
                </label>
                <label class="panel-field">
                    <span class="panel-label">Email</span>
                    <input type="email" wire:model="form.email" class="panel-input" placeholder="client@example.com">
                </label>
                <label class="panel-field">
                    <span class="panel-label">Domain limit</span>
                    <input type="number" min="0" wire:model="form.limit_domains" class="panel-input" placeholder="Unlimited">
                </label>
                <label class="panel-field">
                    <span class="panel-label">Database limit</span>
                    <input type="number" min="0" wire:model="form.limit_databases" class="panel-input" placeholder="Unlimited">
                </label>
                <label class="panel-field">
                    <span class="panel-label">Mailbox limit</span>
                    <input type="number" min="0" wire:model="form.limit_mailboxes" class="panel-input" placeholder="Unlimited">
                </label>
                <label class="panel-field">
                    <span class="panel-label">Disk quota (MB)</span>
                    <input type="number" min="1" wire:model="form.disk_quota_mb" class="panel-input" placeholder="No limit">
                </label>
                <label class="panel-field panel-field--wide">
                    <span class="panel-label">Notes</span>
                    <textarea wire:model="form.notes" rows="2" class="panel-input"></textarea>
                </label>
                <label class="panel-checkbox">
                    <input type="checkbox" wire:model="form.is_active">
                    Active
                </label>
                <div class="panel-actions">
                    <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">{{ $editingId ? 'Save client' : 'Create client' }}</button>
                </div>
            </form>
        </section>

        <section class="panel-card panel-card--clip">
            <div class="panel-card-header">
                <h3 class="panel-title">Clients</h3>
            </div>
            <div class="panel-table-wrap">
                <table class="panel-table">
                    <thead>
                        <tr><th>Name</th><th>Email</th><th>Domains</th><th>Databases</th><th>Limits (domains / DB / mail / disk)</th><th>Status</th><th></th></tr>
                    </thead>
                    <tbody>
                        @forelse ($this->clients() as $client)
                            <tr wire:key="client-{{ $client->getKey() }}">
                                <td><strong>{{ $client->name }}</strong></td>
                                <td>{{ $client->email ?: '—' }}</td>
                                <td>{{ $client->domains_count }}</td>
                                <td>{{ $client->databaseCount() }}</td>
                                <td>
                                    {{ $client->limit_domains ?? '∞' }} /
                                    {{ $client->limit_databases ?? '∞' }} /
                                    {{ $client->limit_mailboxes ?? '∞' }} /
                                    {{ $client->disk_quota_mb ? $client->disk_quota_mb.' MB' : '∞' }}
                                </td>
                                <td><span class="panel-badge {{ $client->is_active ? 'panel-badge--ok' : 'panel-badge--gray' }}">{{ $client->is_active ? 'active' : 'disabled' }}</span></td>
                                <td>
                                    <div class="panel-actions">
                                        <button type="button" wire:click="edit({{ $client->getKey() }})" class="btn btn-secondary btn--small">Edit</button>
                                        <button type="button" wire:click="delete({{ $client->getKey() }})" wire:confirm="Delete client {{ $client->name }}?" class="btn btn-danger btn--small">Delete</button>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="panel-table-empty">No clients yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</x-filament-panels::page>
