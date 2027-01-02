<div class="panel-stack">
    @if ($error)
        <div class="panel-notice panel-notice--danger">
            <p class="panel-notice-title">{{ $isCloudflare ? 'Cloudflare DNS error' : 'PowerDNS error' }}</p>
            <p>{{ $error }}</p>
            @if ($configured && ! $isCloudflare)
                <div class="panel-actions">
                    <button type="button" wire:click="recreateZone" class="btn btn-secondary btn--small">Create the DNS zone again</button>
                </div>
            @endif
        </div>
    @endif

    @if ($isCloudflare)
        <section class="panel-card panel-card--padded panel-stack">
            <div class="panel-row panel-row--between">
                <div>
                    <h3 class="panel-title">Cloudflare DNS · {{ $zone }}</h3>
                    <p class="panel-subtle">
                        DNS for this domain is managed at Cloudflare. Default records point at
                        <span class="panel-mono">{{ $serverIp }}</span>
                        @if ($domain->cloudflare_proxied)
                            with the orange-cloud proxy enabled.
                        @else
                            as DNS only (recommended so Caddy can issue TLS automatically).
                        @endif
                    </p>
                </div>
                <div class="panel-actions">
                    <button type="button" wire:click="provisionCloudflare" wire:loading.attr="disabled" class="btn btn-primary btn--small">
                        {{ $cloudflareConfigured ? 'Update Cloudflare records' : 'Show manual instructions' }}
                    </button>
                </div>
            </div>

            @if (! $cloudflareConfigured)
                <div class="panel-notice panel-notice--warning">
                    <p class="panel-notice-title">Cloudflare API token is not configured</p>
                    <p>
                        Add an API token with <code>Zone:DNS:Edit</code> permission on the domain edit form
                        (or set <code>CLOUDFLARE_API_TOKEN</code> in the server <code>.env</code>) to update records
                        from the panel. Until then, add these records in the Cloudflare dashboard:
                    </p>
                    <ul>
                        <li><span class="panel-mono">A @ → {{ $serverIp }}</span> (or the domain name itself)</li>
                        <li><span class="panel-mono">A www → {{ $serverIp }}</span> (for an apex domain)</li>
                        <li>SSL/TLS mode: <span class="panel-mono">Full (strict)</span></li>
                    </ul>
                </div>
            @elseif ($cloudflareRecords === [])
                <p class="panel-subtle">No DNS records found for this domain in Cloudflare yet. Click “Update Cloudflare records” to create them.</p>
            @else
                <div class="panel-table-wrap">
                    <table class="panel-table">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Type</th>
                                <th>TTL</th>
                                <th>Content</th>
                                <th>Proxy</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($cloudflareRecords as $record)
                                <tr>
                                    <td class="panel-mono">{{ $record['name'] }}</td>
                                    <td><span class="panel-badge">{{ $record['type'] }}</span></td>
                                    <td>{{ $record['ttl'] === 1 ? 'Auto' : $record['ttl'] }}</td>
                                    <td class="panel-mono panel-truncate" title="{{ $record['content'] }}">{{ $record['content'] }}</td>
                                    <td>{{ $record['proxied'] ? 'Proxied' : 'DNS only' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        @if ($cloudflareConfigured)
            <section class="panel-card panel-card--padded panel-stack">
                <div>
                    <h3 class="panel-title">Preset records</h3>
                    <p class="panel-subtle">Create standard mail/DNS records in Cloudflare in one click. Existing records are kept; unsupported record types are reported.</p>
                </div>
                <div class="panel-form-grid">
                    <label class="panel-field panel-field--wide">
                        <span class="panel-label">Preset</span>
                        <select wire:model="preset" class="panel-input">
                            @foreach (\App\Services\Dns\DnsPresetManager::PRESETS as $key => $label)
                                <option value="{{ $key }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <div class="panel-actions">
                        <button type="button" wire:click="applyPreset" wire:loading.attr="disabled" class="btn btn-primary">Apply preset</button>
                    </div>
                </div>
            </section>

            <section class="panel-card panel-card--padded panel-stack">
                <div>
                    <h3 class="panel-title">Import records</h3>
                    <p class="panel-subtle">One record per line: <code>name TYPE ttl content</code>. Cloudflare supports A, AAAA, CNAME, MX, TXT, NS, SRV, CAA and PTR.</p>
                </div>
                <form wire:submit="importZone" class="panel-stack--tight">
                    <label class="panel-field panel-field--wide">
                        <span class="panel-label">Zone records</span>
                        <textarea wire:model="importText" rows="4" class="panel-input panel-mono" placeholder="www A 3600 203.0.113.10"></textarea>
                        @error('importText') <span class="panel-text-danger">{{ $message }}</span> @enderror
                    </label>
                    <div class="panel-actions">
                        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Import records</button>
                    </div>
                </form>
            </section>
        @endif
    @else
        @if (! $configured)
            <div class="panel-notice panel-notice--warning">
                <p class="panel-notice-title">PowerDNS is not connected yet</p>
                <p>
                    The server installer connects PowerDNS automatically. If it was installed later or the server
                    configuration changed, open the <a href="{{ \App\Filament\Pages\Setup::getUrl() }}" wire:navigate class="panel-link">Setup page</a>
                    and run the PowerDNS install again, or re-run <code>deploy/install.sh</code> on the server.
                    No manual API keys are needed.
                </p>
                <p>
                    If this domain uses Cloudflare instead, change its DNS provider on the domain edit form.
                </p>
            </div>
        @endif

        @if ($configured)
            <section class="panel-card panel-card--padded panel-stack">
                <div class="panel-row panel-row--between">
                    <div>
                        <h3 class="panel-title">Preset records</h3>
                        <p class="panel-subtle">Create the standard mail/DNS records in one click. Existing records are kept.</p>
                    </div>
                </div>
                <div class="panel-form-grid">
                    <label class="panel-field panel-field--wide">
                        <span class="panel-label">Preset</span>
                        <select wire:model="preset" class="panel-input">
                            @foreach (\App\Services\Dns\DnsPresetManager::PRESETS as $key => $label)
                                <option value="{{ $key }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <div class="panel-actions">
                        <button type="button" wire:click="applyPreset" wire:loading.attr="disabled" class="btn btn-primary">Apply preset</button>
                    </div>
                </div>
            </section>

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
                                @foreach (\App\Services\Dns\PowerDnsClient::RECORD_TYPES as $type)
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
                                @foreach (\App\Services\Dns\PowerDnsClient::RECORD_TYPES as $type)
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

            <section class="panel-card panel-card--padded panel-stack">
                <div class="panel-row panel-row--between">
                    <div>
                        <h3 class="panel-title">Import / export zone</h3>
                        <p class="panel-subtle">One record per line: <code>name TYPE ttl content</code>. MX content can include its priority.</p>
                    </div>
                    <div class="panel-actions">
                        <button type="button" wire:click="loadExport" class="btn btn-secondary btn--small">Export records</button>
                    </div>
                </div>
                @if ($exportText !== '')
                    <textarea readonly rows="6" class="panel-input panel-mono">{{ $exportText }}</textarea>
                @endif
                <form wire:submit="importZone" class="panel-stack--tight">
                    <label class="panel-field panel-field--wide">
                        <span class="panel-label">Import records</span>
                        <textarea wire:model="importText" rows="4" class="panel-input panel-mono" placeholder="www A 3600 203.0.113.10"></textarea>
                        @error('importText') <span class="panel-text-danger">{{ $message }}</span> @enderror
                    </label>
                    <div class="panel-actions">
                        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Import records</button>
                    </div>
                </form>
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
    @endif
</div>
