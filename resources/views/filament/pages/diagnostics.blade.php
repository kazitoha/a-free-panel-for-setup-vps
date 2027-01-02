<x-filament-panels::page>
    <div class="panel-stack">
        <div class="panel-page-intro">
            <div class="panel-page-intro-text">
                <h2 class="panel-title">Diagnostics</h2>
                <p class="panel-subtle">DNS propagation, blocklist, port and mail connectivity checks. Public status page: <a href="{{ route('status') }}" target="_blank" class="panel-link">{{ route('status') }}</a></p>
            </div>
        </div>

        @if ($error)
            <div class="panel-notice panel-notice--danger">
                <p class="panel-notice-title">Check failed</p>
                <p>{{ $error }}</p>
            </div>
        @endif

        <div class="panel-grid-2">
            <section class="panel-card panel-card--padded panel-stack--tight">
                <div>
                    <h3 class="panel-title">DNS propagation</h3>
                    <p class="panel-subtle">Queries Google and Cloudflare DNS over HTTPS and compares the answers.</p>
                </div>
                <form wire:submit="checkDns" class="panel-form-grid">
                    <label class="panel-field">
                        <span class="panel-label">Domain</span>
                        <input type="text" wire:model="dnsDomain" class="panel-input" placeholder="example.com">
                    </label>
                    <label class="panel-field">
                        <span class="panel-label">Type</span>
                        <select wire:model="dnsType" class="panel-input">
                            @foreach (['A','AAAA','CNAME','MX','TXT','NS','CAA','SRV'] as $type)
                                <option value="{{ $type }}">{{ $type }}</option>
                            @endforeach
                        </select>
                    </label>
                    <div class="panel-actions">
                        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Check DNS</button>
                    </div>
                </form>
                @if ($dnsResult)
                    <p class="panel-subtle">Consistent: <span class="panel-badge {{ $dnsResult['consistent'] ? 'panel-badge--ok' : 'panel-badge--warn' }}">{{ $dnsResult['consistent'] ? 'yes' : 'no' }}</span></p>
                    <table class="panel-table">
                        <thead><tr><th>Resolver</th><th>Records</th><th>Status</th></tr></thead>
                        <tbody>
                            @foreach ($dnsResult['resolvers'] as $row)
                                <tr>
                                    <td>{{ $row['name'] }}</td>
                                    <td class="panel-mono">{{ $row['records'] === [] ? '—' : implode(', ', $row['records']) }}</td>
                                    <td>{{ $row['ok'] ? 'ok' : ($row['error'] ?? 'error') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </section>

            <section class="panel-card panel-card--padded panel-stack--tight">
                <div>
                    <h3 class="panel-title">Blacklist check</h3>
                    <p class="panel-subtle">Checks a domain or IPv4 address against common DNS blocklists.</p>
                </div>
                <form wire:submit="checkBlacklist" class="panel-form-grid">
                    <label class="panel-field panel-field--wide">
                        <span class="panel-label">Domain or IPv4</span>
                        <input type="text" wire:model="blacklistTarget" class="panel-input" placeholder="example.com or 203.0.113.10">
                    </label>
                    <div class="panel-actions">
                        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Check blacklists</button>
                    </div>
                </form>
                @if ($blacklistResult)
                    <p class="panel-subtle">Listed on <strong>{{ $blacklistResult['listed'] }}</strong> of {{ count($blacklistResult['results']) }} lists.</p>
                    <table class="panel-table">
                        <tbody>
                            @foreach ($blacklistResult['results'] as $row)
                                <tr>
                                    <td class="panel-mono">{{ $row['zone'] }}</td>
                                    <td><span class="panel-badge {{ $row['listed'] ? 'panel-badge--danger' : 'panel-badge--ok' }}">{{ $row['listed'] ? 'listed' : 'clean' }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </section>

            <section class="panel-card panel-card--padded panel-stack--tight">
                <div>
                    <h3 class="panel-title">Port checker</h3>
                    <p class="panel-subtle">Tests a TCP connection from the server.</p>
                </div>
                <form wire:submit="checkPort" class="panel-form-grid">
                    <label class="panel-field">
                        <span class="panel-label">Host</span>
                        <input type="text" wire:model="portHost" class="panel-input" placeholder="example.com or 127.0.0.1">
                    </label>
                    <label class="panel-field">
                        <span class="panel-label">Port</span>
                        <input type="number" min="1" max="65535" wire:model="portNumber" class="panel-input">
                    </label>
                    <div class="panel-actions">
                        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Check port</button>
                    </div>
                </form>
                @if ($portResult)
                    <p class="panel-text">
                        <span class="panel-badge {{ $portResult['open'] ? 'panel-badge--ok' : 'panel-badge--danger' }}">{{ $portResult['open'] ? 'open' : 'closed' }}</span>
                        <span class="panel-mono">{{ $portResult['host'] }}:{{ $portResult['port'] }}</span> · {{ $portResult['latency_ms'] }} ms
                        @if ($portResult['error']) · {{ $portResult['error'] }} @endif
                    </p>
                @endif
            </section>

            <section class="panel-card panel-card--padded panel-stack--tight">
                <div>
                    <h3 class="panel-title">SMTP / IMAP test</h3>
                    <p class="panel-subtle">Connects and reads the server banner (TLS for IMAP/IMAPS).</p>
                </div>
                <form wire:submit="checkMail" class="panel-form-grid">
                    <label class="panel-field">
                        <span class="panel-label">Protocol</span>
                        <select wire:model="mailProtocol" class="panel-input">
                            <option value="smtp">SMTP (port 25/587)</option>
                            <option value="imaps">IMAPS (port 993)</option>
                            <option value="imap">IMAP STARTTLS-less check (143)</option>
                        </select>
                    </label>
                    <label class="panel-field">
                        <span class="panel-label">Host</span>
                        <input type="text" wire:model="mailHost" class="panel-input" placeholder="mail.example.com">
                    </label>
                    <label class="panel-field">
                        <span class="panel-label">Port</span>
                        <input type="number" min="1" max="65535" wire:model="mailPort" class="panel-input">
                    </label>
                    <div class="panel-actions">
                        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Test connection</button>
                    </div>
                </form>
                @if ($mailResult)
                    <p class="panel-text">
                        <span class="panel-badge {{ $mailResult['ok'] ? 'panel-badge--ok' : 'panel-badge--danger' }}">{{ $mailResult['ok'] ? 'ok' : 'failed' }}</span>
                        {{ $mailResult['latency_ms'] }} ms
                        @if ($mailResult['banner']) · <span class="panel-mono">{{ $mailResult['banner'] }}</span> @endif
                        @if ($mailResult['error']) · {{ $mailResult['error'] }} @endif
                    </p>
                @endif
            </section>
        </div>
    </div>
</x-filament-panels::page>
