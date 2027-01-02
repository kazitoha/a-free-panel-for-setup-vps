<x-filament-panels::page>
    @php
        $configured = $this->configured();
        $domains = $configured ? $this->domains() : [];
        $selected = $configured && $this->domain ? $this->selectedDomain() : [];
        $users = $configured && $this->domain ? $this->users() : [];
        $aliases = $configured && $this->domain ? $this->aliases() : [];
        $queue = $this->queue();
        $dns = [
            'MX' => $selected['dns_mx'] ?? null,
            'SPF' => $selected['dns_spf'] ?? null,
            'DKIM' => $selected['dns_dkim'] ?? null,
            'DMARC' => $selected['dns_dmarc'] ?? null,
            'DMARC report' => $selected['dns_dmarc_report'] ?? null,
            'TLSA' => isset($selected['dns_tlsa']) && is_array($selected['dns_tlsa']) ? implode("\n", $selected['dns_tlsa']) : ($selected['dns_tlsa'] ?? null),
        ];
    @endphp

    <div class="panel-stack">
        @if (! $configured)
            @php $pendingMailu = $this->pendingMailuInstall(); @endphp
            <section class="panel-card panel-card--padded panel-stack--tight" @if ($pendingMailu) wire:poll.10s @endif>
                <div class="panel-row panel-row--between">
                    <div>
                        <h2 class="panel-title">Mail system</h2>
                        <p class="panel-subtle">Install Mailu on this server: webmail, admin UI, SMTP/IMAP services and a Caddy site for the mail hostname.</p>
                    </div>
                    @if ($pendingMailu)
                        <span class="panel-badge panel-badge--warn">{{ $pendingMailu->status === 'running' ? 'Installing…' : 'Queued' }}</span>
                    @endif
                </div>

                @if ($pendingMailu)
                    <p class="panel-subtle">
                        Mailu installation is {{ $pendingMailu->status === 'running' ? 'running' : 'queued' }}. The scheduler runs it within a minute;
                        progress is shown on the <a href="{{ \App\Filament\Pages\Setup::getUrl() }}" wire:navigate class="panel-link">Setup page</a>.
                    </p>
                @else
                    <form wire:submit="installMailu" class="panel-form-grid">
                        <label class="panel-field">
                            <span class="panel-label">Mail hostname</span>
                            <input type="text" wire:model="mailHostname" class="panel-input" placeholder="mail.example.com" autocomplete="off">
                            @error('mailHostname')
                                <span class="panel-field-error">{{ $message }}</span>
                            @enderror
                        </label>
                        <label class="panel-field">
                            <span class="panel-label">Mail domain</span>
                            <input type="text" wire:model="mailDomain" class="panel-input" placeholder="example.com" autocomplete="off">
                            @error('mailDomain')
                                <span class="panel-field-error">{{ $message }}</span>
                            @enderror
                        </label>
                        <div class="panel-actions">
                            <button type="submit" wire:loading.attr="disabled" wire:confirm="Install the Mailu mail system now? This runs in the background and may take a few minutes." class="btn btn-primary">
                                Install mail system
                            </button>
                        </div>
                    </form>
                @endif
            </section>

            <div class="panel-notice panel-notice--warning">
                <p class="panel-notice-title">Mailu API is not configured</p>
                <p>
                    Re-run the installer to auto-detect a local Mailu installation and connect it
                    (enables <code>API=true</code>, generates <code>API_TOKEN</code> and writes <code>MAILU_*</code> to the panel's <code>.env</code>).
                    For a remote or custom Mailu, add <code>MAILU_API_URL</code> and <code>MAILU_API_TOKEN</code>
                    (plus optional <code>MAILU_WEB_URL</code>) to the server <code>.env</code>.
                </p>
            </div>
        @else
            <div class="panel-page-intro">
                <div class="panel-page-intro-text">
                    <h2 class="panel-title">Domains, mailboxes &amp; aliases</h2>
                    <p class="panel-subtle">Managed through the Mailu REST API. Every change is recorded in the activity log.</p>
                </div>
                <div class="panel-actions">
                    @if ($this->webUrl() !== '')
                        <a href="{{ $this->webUrl() }}" target="_blank" rel="noopener" class="btn btn-secondary">Open Mailu</a>
                    @endif
                    @if ($this->domain)
                        <a href="{{ \App\Filament\Resources\Domains\DomainResource::getUrl() }}" class="btn btn-secondary" wire:navigate>Domains DNS</a>
                    @endif
                </div>
            </div>

            @if ($error)
                <div class="panel-notice panel-notice--warning">
                    <p class="panel-notice-title">Mailu API error</p>
                    <p>{{ $error }}</p>
                </div>
            @endif

            @if ($credentials)
                <div class="panel-notice panel-notice--success">
                    <p class="panel-notice-title">{{ $credentials['label'] }}</p>
                    <p class="panel-mono">Email: {{ $credentials['email'] }}</p>
                    <p class="panel-mono">Password: {{ $credentials['password'] }}</p>
                    <div class="panel-actions">
                        <button type="button" wire:click="$set('credentials', null)" class="btn btn-secondary btn--small">Hide</button>
                    </div>
                </div>
            @endif

            <x-panel-tabs :tabs="[
                'overview' => ['label' => 'Domains & DNS', 'description' => 'Mail domains and DNS records', 'icon' => 'heroicon-o-globe-alt'],
                'mailboxes' => ['label' => 'Mailboxes', 'description' => 'Create and manage mailboxes', 'icon' => 'heroicon-o-inbox'],
                'aliases' => ['label' => 'Aliases', 'description' => 'Forwarding addresses for mail domains', 'icon' => 'heroicon-o-at-symbol'],
                'queue' => ['label' => 'Mail queue', 'description' => 'Outgoing mail queue and status', 'icon' => 'heroicon-o-envelope'],
            ]" :active="$tab">

            @if ($tab === 'overview')
            <div class="panel-grid-2">
                <section class="panel-card panel-card--padded panel-stack--tight">
                    <div>
                        <h3 class="panel-title">Select domain</h3>
                        <p class="panel-subtle">{{ count($domains) }} mail domain(s) in Mailu.</p>
                    </div>
                    <label class="panel-field">
                        <span class="panel-label">Mail domain</span>
                        <select wire:model.live="domain" class="panel-input">
                            @forelse ($domains as $item)
                                <option value="{{ $item['name'] ?? '' }}">{{ $item['name'] ?? '' }}</option>
                            @empty
                                <option value="">No domains yet</option>
                            @endforelse
                        </select>
                    </label>
                </section>

                <section class="panel-card panel-card--padded panel-stack--tight">
                    <div>
                        <h3 class="panel-title">Add domain</h3>
                        <p class="panel-subtle">Create the domain here, then add the DNS records below to your zone.</p>
                    </div>
                    <form wire:submit="createDomain" class="panel-form-grid">
                        <label class="panel-field panel-field--wide">
                            <span class="panel-label">Domain name</span>
                            <input type="text" wire:model="newDomain" class="panel-input" placeholder="example.com">
                        </label>
                        <div class="panel-actions">
                            <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Add domain</button>
                        </div>
                    </form>
                </section>
            </div>

            @if ($selected !== [])
                @php $dnsChecks = $this->mailDnsChecks(); @endphp
                @if ($dnsChecks !== [])
                <section class="panel-card panel-card--clip">
                    <div class="panel-card-header">
                        <h3 class="panel-title">Mail DNS health · {{ $selected['name'] ?? $domain }}</h3>
                    </div>
                    <div class="panel-table-wrap">
                        <table class="panel-table">
                            <thead>
                                <tr><th>Record</th><th>Status</th><th>Expected</th><th>Published</th></tr>
                            </thead>
                            <tbody>
                                @foreach ($dnsChecks as $check)
                                    <tr>
                                        <td><strong>{{ $check['label'] }}</strong></td>
                                        <td>
                                            <span @class([
                                                'panel-badge',
                                                'panel-badge--ok' => $check['status'] === 'ok',
                                                'panel-badge--warn' => in_array($check['status'], ['missing', 'mismatch', 'not_set'], true),
                                                'panel-badge--gray' => $check['status'] === 'unknown',
                                            ])>{{ $check['status'] }}</span>
                                        </td>
                                        <td class="panel-mono panel-truncate">{{ $check['expected'] }}</td>
                                        <td class="panel-mono panel-truncate">{{ $check['actual'] ?? '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>
                @endif

                <section class="panel-card panel-card--padded panel-stack--tight">
                    <div>
                        <h3 class="panel-title">DNS records for {{ $selected['name'] ?? $domain }}</h3>
                        <p class="panel-subtle">Values reported by Mailu (MX, SPF, DKIM, DMARC). Publish them in the DNS zone.</p>
                    </div>
                    <div class="panel-stack--tight">
                        @foreach ($dns as $label => $value)
                            @if (is_string($value) && trim($value) !== '')
                                <div>
                                    <p class="panel-label">{{ $label }}</p>
                                    <pre class="panel-code-block panel-code-block--wrap">{{ trim($value) }}</pre>
                                </div>
                            @endif
                        @endforeach
                    </div>
                </section>
            @endif
            @elseif ($tab === 'mailboxes')
            <section class="panel-card panel-card--clip">
                <div class="panel-card-header">
                    <h3 class="panel-title">Mailboxes{{ $domain ? ' · '.$domain : '' }}</h3>
                </div>
                <div class="panel-table-wrap">
                    <table class="panel-table">
                        <thead>
                            <tr>
                                <th>Email</th>
                                <th>Name</th>
                                <th>Quota</th>
                                <th>Status</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($users as $user)
                                @php
                                    $quota = (int) ($user['quota_bytes'] ?? 0);
                                    $used = (int) ($user['quota_bytes_used'] ?? 0);
                                @endphp
                                <tr wire:key="mu-{{ $user['email'] ?? '' }}">
                                    <td><span class="panel-mono">{{ $user['email'] ?? '' }}</span></td>
                                    <td>{{ $user['displayed_name'] ?? '—' }}</td>
                                    <td>
                                        {{ $this->humanBytes($used) }}
                                        @if ($quota > 0)
                                            / {{ $this->humanBytes($quota) }}
                                        @endif
                                    </td>
                                    <td>
                                        <span @class([
                                            'panel-badge',
                                            'panel-badge--ok' => (bool) ($user['enabled'] ?? true),
                                            'panel-badge--gray' => ! (bool) ($user['enabled'] ?? true),
                                        ])>{{ ($user['enabled'] ?? true) ? 'enabled' : 'disabled' }}</span>
                                    </td>
                                    <td>
                                        <div class="panel-actions">
                                            <button type="button"
                                                    wire:click="startMailboxEdit('{{ $user['email'] ?? '' }}')"
                                                    class="btn btn-secondary btn--small">
                                                Edit
                                            </button>
                                            <button type="button"
                                                    wire:click="resetUserPassword('{{ $user['email'] ?? '' }}')
                                                    wire:confirm="Reset the password for {{ $user['email'] ?? '' }}? A new random password will be shown once."
                                                    wire:loading.attr="disabled"
                                                    class="btn btn-secondary btn--small">
                                                Reset password
                                            </button>
                                            <button type="button"
                                                    wire:click="deleteUser('{{ $user['email'] ?? '' }}')"
                                                    wire:confirm="Delete mailbox {{ $user['email'] ?? '' }}? Mail stays on disk but the account is removed."
                                                    wire:loading.attr="disabled"
                                                    class="btn btn-danger btn--small">
                                                Delete
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="panel-table-empty">No mailboxes in this domain yet.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>

            @if ($editingMailbox)
            <section class="panel-card panel-card--padded panel-stack">
                <div class="panel-row panel-row--between">
                    <div>
                        <h3 class="panel-title">Edit mailbox · {{ $editingMailbox }}</h3>
                        <p class="panel-subtle">Quota, spam filtering, forwarding and auto-reply are stored in Mailu.</p>
                    </div>
                    <button type="button" wire:click="cancelMailboxEdit" class="btn btn-secondary btn--small">Cancel</button>
                </div>
                <form wire:submit="saveMailboxEdit" class="panel-form-grid">
                    <label class="panel-field">
                        <span class="panel-label">Quota (MB, 0 = unlimited)</span>
                        <input type="number" min="0" wire:model="mailboxForm.quota_mb" class="panel-input">
                    </label>
                    <label class="panel-checkbox">
                        <input type="checkbox" wire:model="mailboxForm.enabled">
                        Mailbox enabled
                    </label>
                    <label class="panel-checkbox">
                        <input type="checkbox" wire:model="mailboxForm.spam_enabled">
                        Spam filtering
                    </label>
                    <label class="panel-checkbox">
                        <input type="checkbox" wire:model="mailboxForm.forward_enabled">
                        Forward copies
                    </label>
                    <label class="panel-field panel-field--wide">
                        <span class="panel-label">Forward to (comma separated)</span>
                        <input type="text" wire:model="mailboxForm.forward_destination" class="panel-input" placeholder="owner@example.com">
                    </label>
                    <label class="panel-checkbox">
                        <input type="checkbox" wire:model="mailboxForm.autoresponder_enabled">
                        Auto-reply enabled
                    </label>
                    <label class="panel-field">
                        <span class="panel-label">Auto-reply subject</span>
                        <input type="text" wire:model="mailboxForm.autoresponder_subject" class="panel-input" placeholder="Out of office">
                    </label>
                    <label class="panel-field panel-field--wide">
                        <span class="panel-label">Auto-reply message</span>
                        <textarea wire:model="mailboxForm.autoresponder_body" rows="3" class="panel-input"></textarea>
                    </label>
                    <div class="panel-actions">
                        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Save mailbox</button>
                    </div>
                </form>
            </section>
            @endif

            <section class="panel-card panel-card--padded panel-stack">
                <div>
                    <h3 class="panel-title">Create mailbox</h3>
                    <p class="panel-subtle">Leave the password blank to generate one (shown once after creation).</p>
                </div>
                <form wire:submit="createUser" class="panel-form-grid">
                    <label class="panel-field">
                        <span class="panel-label">Mailbox (before @)</span>
                        <input type="text" wire:model="newUser.local" class="panel-input" placeholder="info">
                    </label>
                    <label class="panel-field">
                        <span class="panel-label">Display name</span>
                        <input type="text" wire:model="newUser.name" class="panel-input" placeholder="Info">
                    </label>
                    <label class="panel-field">
                        <span class="panel-label">Password (optional)</span>
                        <input type="text" wire:model="newUser.password" class="panel-input" placeholder="Generate if blank">
                    </label>
                    <label class="panel-field">
                        <span class="panel-label">Quota (MB, 0 = unlimited)</span>
                        <input type="number" min="0" wire:model="newUser.quota_mb" class="panel-input">
                    </label>
                    <div class="panel-actions">
                        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Create mailbox</button>
                    </div>
                </form>
            </section>
            @elseif ($tab === 'aliases')
            <section class="panel-card panel-card--clip">
                <div class="panel-card-header">
                    <h3 class="panel-title">Aliases{{ $domain ? ' · '.$domain : '' }}</h3>
                </div>
                <div class="panel-table-wrap">
                    <table class="panel-table">
                        <thead>
                            <tr>
                                <th>Alias</th>
                                <th>Destination(s)</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($aliases as $alias)
                                <tr wire:key="ma-{{ $alias['email'] ?? '' }}">
                                    <td><span class="panel-mono">{{ $alias['email'] ?? '' }}</span></td>
                                    <td>{{ implode(', ', (array) ($alias['destination'] ?? [])) }}</td>
                                    <td>
                                        <button type="button"
                                                wire:click="deleteAlias('{{ $alias['email'] ?? '' }}')"
                                                wire:confirm="Delete alias {{ $alias['email'] ?? '' }}?"
                                                wire:loading.attr="disabled"
                                                class="btn btn-danger btn--small">
                                            Delete
                                        </button>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="3" class="panel-table-empty">No aliases in this domain yet.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="panel-card panel-card--padded panel-stack">
                <div>
                    <h3 class="panel-title">Create alias</h3>
                    <p class="panel-subtle">Destinations must be existing mailboxes or external addresses; separate multiple with commas.</p>
                </div>
                <form wire:submit="createAlias" class="panel-form-grid">
                    <label class="panel-field">
                        <span class="panel-label">Alias (before @)</span>
                        <input type="text" wire:model="newAlias.local" class="panel-input" placeholder="sales (or @ for catch-all)">
                    </label>
                    <label class="panel-field panel-field--wide">
                        <span class="panel-label">Destinations</span>
                        <input type="text" wire:model="newAlias.destinations" class="panel-input" placeholder="info@{{ $domain ?? 'example.com' }}, owner@example.com">
                    </label>
                    <div class="panel-actions">
                        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Create alias</button>
                    </div>
                </form>
            </section>
            @else
            <section class="panel-card panel-card--padded panel-stack--tight">
                <div>
                    <h3 class="panel-title">Mail queue</h3>
                    <p class="panel-subtle">
                        Cached output of <code>postqueue -p</code> from the Mailu postfix container, refreshed every minute
                        @if ($queue['at'])
                            · last refresh {{ \Illuminate\Support\Carbon::parse($queue['at'])->timezone(config('app.timezone'))->diffForHumans() }}
                        @endif
                    </p>
                </div>
                <div class="panel-actions">
                    <button type="button" wire:click="flushQueue" wire:loading.attr="disabled" wire:confirm="Ask Postfix to retry every queued message now?" class="btn btn-secondary btn--small">Flush queue</button>
                </div>
                @if ($queue['available'] === null)
                    <p class="panel-subtle">No queue snapshot yet — wait for the next scheduler tick.</p>
                @elseif ($queue['error'])
                    <div class="panel-notice panel-notice--warning">
                        <p class="panel-notice-title">Could not read the mail queue</p>
                        <p>{{ $queue['error'] }}</p>
                    </div>
                @else
                    <pre class="panel-code-block panel-code-block--wrap">{{ $queue['output'] !== '' ? $queue['output'] : 'The mail queue is empty.' }}</pre>
                @endif
            </section>
            @endif
        @endif
        </x-panel-tabs>
    </div>
</x-filament-panels::page>
