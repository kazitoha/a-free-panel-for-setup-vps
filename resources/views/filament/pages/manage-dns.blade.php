<x-filament-panels::page>
    <div class="panel-stack" @if ($zone) wire:poll.60s @endif>
        @if (! $this->configured())
            <div class="panel-notice panel-notice--warning">
                <p class="panel-notice-title">PowerDNS API is not configured</p>
                <p>
                    Set <code>PDNS_API_URL</code> and <code>PDNS_API_KEY</code> in the server <code>.env</code>
                    (the installer enables the PowerDNS webserver/API on <code>127.0.0.1:8081</code>).
                    Until then the panel cannot read or change DNS zones.
                </p>
            </div>
        @endif

        @if ($error)
            <div class="panel-notice panel-notice--danger">
                <p class="panel-notice-title">PowerDNS error</p>
                <p>{{ $error }}</p>
            </div>
        @endif

        @if ($zone === null)
            <section class="panel-card panel-card--padded panel-stack">
                <div>
                    <h2 class="panel-title">Create a DNS zone</h2>
                    <p class="panel-text">
                        Zones are served by PowerDNS on this server. Add the nameservers below at your domain registrar
                        (and glue records pointing to this server's IP if the nameservers are subdomains of a zone hosted here).
                    </p>
                </div>

                <form wire:submit="createZone" class="panel-form-grid">
                    <label class="panel-field">
                        <span class="panel-label">Domain</span>
                        <input type="text" wire:model="newZone.name" class="panel-input" placeholder="example.com">
                        @error('newZone.name') <span class="panel-text-danger">{{ $message }}</span> @enderror
                    </label>

                    <label class="panel-field">
                        <span class="panel-label">Nameservers (comma separated)</span>
                        <input type="text" wire:model="newZone.nameservers" class="panel-input" placeholder="ns1.example.com, ns2.example.com">
                        @error('newZone.nameservers') <span class="panel-text-danger">{{ $message }}</span> @enderror
                    </label>

                    <div class="panel-actions">
                        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Create zone</button>
                    </div>
                </form>
            </section>

            <section class="panel-card panel-card--clip">
                <div class="panel-card-header">
                    <h2 class="panel-title">Zones</h2>
                </div>
                <div class="panel-table-wrap">
                    <table class="panel-table">
                        <thead>
                            <tr>
                                <th>Zone</th>
                                <th>Kind</th>
                                <th>Serial</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($this->zones() as $item)
                                <tr>
                                    <td>
                                        <button type="button" wire:click="openZone('{{ $item['name'] }}')" class="panel-link">
                                            {{ $item['name'] }}
                                        </button>
                                    </td>
                                    <td><span class="panel-badge">{{ $item['kind'] }}</span></td>
                                    <td>{{ $item['serial'] ?? '—' }}</td>
                                    <td>
                                        <button type="button" wire:click="openZone('{{ $item['name'] }}')" class="btn btn-secondary btn--small">
                                            Manage records
                                        </button>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="panel-table-empty">
                                        {{ $this->configured() ? 'No DNS zones found.' : 'Connect the PowerDNS API to list zones.' }}
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        @else
            <div class="panel-row panel-row--between">
                <div>
                    <p class="panel-subtle">DNS zone</p>
                    <h2 class="panel-title">{{ $zone }}</h2>
                </div>
                <div class="panel-actions">
                    <button type="button" wire:click="backToZones" class="btn btn-secondary">Back to zones</button>
                    <button type="button"
                            wire:click="deleteZone"
                            wire:confirm="Delete the whole DNS zone {{ $zone }}? Every record in it will be removed."
                            class="btn btn-danger">
                        Delete zone
                    </button>
                </div>
            </div>

            <section class="panel-card panel-card--padded panel-stack">
                <h3 class="panel-title">{{ $editRecord ? 'Edit record' : 'Add a record' }}</h3>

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
                    <h2 class="panel-title">Records</h2>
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
                            @forelse ($this->records() as $index => $record)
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
                                    <td colspan="6" class="panel-table-empty">No records in this zone.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    </div>
</x-filament-panels::page>
