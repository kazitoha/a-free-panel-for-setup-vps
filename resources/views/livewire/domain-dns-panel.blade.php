<div class="panel-stack">
    @if (! $configured)
        <div class="panel-notice panel-notice--warning">
            <p class="panel-notice-title">PowerDNS API is not configured</p>
            <p>
                Set <code>PDNS_API_URL</code> and <code>PDNS_API_KEY</code> in the server <code>.env</code>.
                Until then the panel cannot read or change DNS records for this domain.
            </p>
        </div>
    @endif

    @if ($error)
        <div class="panel-notice panel-notice--danger">
            <p class="panel-notice-title">PowerDNS error</p>
            <p>{{ $error }}</p>
            @if ($configured)
                <div class="panel-actions">
                    <button type="button" wire:click="recreateZone" class="btn btn-secondary btn--small">Create the DNS zone again</button>
                </div>
            @endif
        </div>
    @endif

    @if ($configured)
        <section class="panel-card panel-card--padded panel-stack">
            <div class="panel-row panel-row--between">
                <div>
                    <h3 class="panel-title">{{ $editRecord ? 'Edit record' : 'Add a record' }}</h3>
                    <p class="panel-subtle">Zone: <span class="panel-mono">{{ $zone }}</span> · records are served by PowerDNS on this server.</p>
                </div>
                <div class="panel-actions">
                    <button type="button" wire:click="refreshRecords" class="btn btn-secondary btn--small">Refresh</button>
                </div>
            </div>

            @if ($editRecord)
                <form wire:submit="saveEdit" class="panel-form-grid">
                    <label class="panel-field">
                        <span class="panel-label">Name</span>
                        <input type="text" wire:model="editRecord.name" class="panel-input" placeholder="@ or www">
                        @error('editRecord.name') <span class="panel-text-danger">{{ $message }}</span> @enderror
                    </label>
                    <label class="panel-field">
                        <span class="panel-label">Type</span>
                        <select wire:model="editRecord.type" class="panel-input">
                            @foreach (\App\Services\PowerDnsClient::RECORD_TYPES as $type)
                                <option value="{{ $type }}">{{ $type }}</option>
                            @endforeach
                        </select>
                        @error('editRecord.type') <span class="panel-text-danger">{{ $message }}</span> @enderror
                    </label>
                    <label class="panel-field">
                        <span class="panel-label">TTL</span>
                        <input type="number" wire:model="editRecord.ttl" class="panel-input" min="60" max="86400">
                        @error('editRecord.ttl') <span class="panel-text-danger">{{ $message }}</span> @enderror
                    </label>
                    <label class="panel-field">
                        <span class="panel-label">Priority (MX)</span>
                        <input type="number" wire:model="editRecord.priority" class="panel-input" min="0" max="65535" placeholder="10">
                        @error('editRecord.priority') <span class="panel-text-danger">{{ $message }}</span> @enderror
                    </label>
                    <label class="panel-field panel-field--wide">
                        <span class="panel-label">Content</span>
                        <input type="text" wire:model="editRecord.content" class="panel-input" placeholder="203.0.113.10 or mail.example.com">
                        @error('editRecord.content') <span class="panel-text-danger">{{ $message }}</span> @enderror
                    </label>
                    <div class="panel-actions">
                        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Save record</button>
                        <button type="button" wire:click="cancelEdit" class="btn btn-secondary">Cancel</button>
                    </div>
                </form>
            @else
                <form wire:submit="createRecord" class="panel-form-grid">
                    <label class="panel-field">
                        <span class="panel-label">Name</span>
                        <input type="text" wire:model="newRecord.name" class="panel-input" placeholder="@ or www">
                        @error('newRecord.name') <span class="panel-text-danger">{{ $message }}</span> @enderror
                    </label>
                    <label class="panel-field">
                        <span class="panel-label">Type</span>
                        <select wire:model.live="newRecord.type" class="panel-input">
                            @foreach (\App\Services\PowerDnsClient::RECORD_TYPES as $type)
                                <option value="{{ $type }}">{{ $type }}</option>
                            @endforeach
                        </select>
                        @error('newRecord.type') <span class="panel-text-danger">{{ $message }}</span> @enderror
                    </label>
                    <label class="panel-field">
                        <span class="panel-label">TTL</span>
                        <input type="number" wire:model="newRecord.ttl" class="panel-input" min="60" max="86400">
                        @error('newRecord.ttl') <span class="panel-text-danger">{{ $message }}</span> @enderror
                    </label>
                    <label class="panel-field">
                        <span class="panel-label">Priority</span>
                        <input type="number" wire:model="newRecord.priority" class="panel-input" min="0" max="65535" placeholder="MX only">
                        @error('newRecord.priority') <span class="panel-text-danger">{{ $message }}</span> @enderror
                    </label>
                    <label class="panel-field panel-field--wide">
                        <span class="panel-label">Content</span>
                        <input type="text" wire:model="newRecord.content" class="panel-input" placeholder="203.0.113.10 / mail.example.com / v=spf1 ~all">
                        <span class="panel-subtle">
                            TXT values are quoted automatically. For SRV enter <code>priority weight port target</code>.
                        </span>
                        @error('newRecord.content') <span class="panel-text-danger">{{ $message }}</span> @enderror
                    </label>
                    <div class="panel-actions">
                        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Add record</button>
                    </div>
                </form>
            @endif
        </section>

        <section class="panel-card panel-card--clip">
            <div class="panel-card-header">
                <h3 class="panel-title">Records · {{ $zone }}</h3>
            </div>
            <div class="panel-table-wrap">
                <table class="panel-table">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Type</th>
                            <th>TTL</th>
                            <th>Content</th>
                            <th>Status</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($records as $index => $record)
                            <tr>
                                <td class="panel-mono">{{ $record['name'] }}</td>
                                <td><span class="panel-badge">{{ $record['type'] }}</span></td>
                                <td>{{ $record['ttl'] }}</td>
                                <td class="panel-mono panel-truncate" title="{{ $record['content'] }}">{{ $record['content'] }}</td>
                                <td>{{ $record['disabled'] ? 'Disabled' : 'Active' }}</td>
                                <td>
                                    @if ($record['type'] !== 'SOA')
                                        <div class="panel-actions">
                                            <button type="button" wire:click="startEdit({{ $index }})" class="btn btn-secondary btn--small">Edit</button>
                                            <button type="button"
                                                    wire:click="deleteRecord({{ $index }})"
                                                    wire:confirm="Delete this {{ $record['type'] }} record?"
                                                    class="btn btn-danger btn--small">
                                                Delete
                                            </button>
                                        </div>
                                    @else
                                        <span class="panel-subtle">Auto</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="panel-table-empty">No records in this zone yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @endif
</div>
