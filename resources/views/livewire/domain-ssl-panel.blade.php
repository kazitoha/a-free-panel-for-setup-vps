<div class="panel-stack">
    @if ($error)
        <div class="panel-notice panel-notice--danger">
            <p class="panel-notice-title">SSL error</p>
            <p>{{ $error }}</p>
        </div>
    @endif

    @if ($message)
        <div class="panel-notice panel-notice--success">
            <p class="panel-notice-title">{{ $message }}</p>
        </div>
    @endif

    <section class="panel-card panel-card--padded panel-stack--tight">
        <div class="panel-row panel-row--between">
            <div>
                <h3 class="panel-title">Certificate · {{ $domain->domain }}</h3>
                <p class="panel-subtle">
                    Mode:
                    <span class="panel-badge {{ $domain->usesCustomSsl() ? 'panel-badge--warn' : 'panel-badge--ok' }}">
                        {{ $domain->usesCustomSsl() ? 'Custom certificate' : 'Automatic (Caddy / Let\'s Encrypt)' }}
                    </span>
                </p>
            </div>
            <div class="panel-actions">
                @if (! $domain->usesCustomSsl())
                    <button type="button" wire:click="reissue" wire:loading.attr="disabled" wire:confirm="Remove the cached certificate and ask Caddy to issue a fresh one?" class="btn btn-secondary btn--small">
                        Reissue certificate
                    </button>
                @else
                    <button type="button" wire:click="useAuto" wire:loading.attr="disabled" wire:confirm="Switch back to Caddy automatic certificates?" class="btn btn-secondary btn--small">
                        Use automatic certificate
                    </button>
                @endif
            </div>
        </div>

        @php $cert = $inspection['cert'] ?? null; @endphp
        @if ($cert)
            <table class="panel-table">
                <tbody>
                    <tr><th style="width:180px">Subject</th><td>{{ $cert['subject'] }}</td></tr>
                    <tr><th>Issuer</th><td>{{ $cert['issuer'] }}</td></tr>
                    <tr><th>Valid from</th><td>{{ $cert['valid_from'] }}</td></tr>
                    <tr><th>Valid to</th><td>{{ $cert['valid_to'] }}</td></tr>
                    <tr>
                        <th>Days left</th>
                        <td>
                            <span @class(['panel-badge', 'panel-badge--danger' => $cert['days_left'] < 7, 'panel-badge--warn' => $cert['days_left'] >= 7 && $cert['days_left'] < 21, 'panel-badge--ok' => $cert['days_left'] >= 21])>
                                {{ $cert['days_left'] }} days
                            </span>
                        </td>
                    </tr>
                    <tr><th>Serial</th><td class="panel-mono">{{ $cert['serial'] }}</td></tr>
                    <tr><th>SANs</th><td class="panel-mono">{{ $cert['sans'] === [] ? '—' : implode(', ', $cert['sans']) }}</td></tr>
                </tbody>
            </table>
        @else
            <div class="panel-notice panel-notice--warning">
                <p class="panel-notice-title">No certificate could be read from the local TLS port</p>
                <p>{{ $inspection['error'] ?? 'The domain may be inactive or Caddy has not issued a certificate yet.' }}</p>
            </div>
        @endif
    </section>

    <section class="panel-card panel-card--padded panel-stack--tight">
        <div>
            <h3 class="panel-title">Install a custom certificate</h3>
            <p class="panel-subtle">Paste a PEM certificate (full chain) and its matching private key. The key is written root-only and never stored in the panel database.</p>
        </div>

        @if (! $this->helperAvailable())
            <div class="panel-notice panel-notice--warning">
                <p class="panel-notice-title">panel-caddy helper is not installed</p>
                <p>Run <code>sudo panel-deploy</code> once to sync the helper, then try again.</p>
            </div>
        @endif

        <form wire:submit="installCustom" class="panel-stack--tight">
            <label class="panel-field">
                <span class="panel-label">Certificate (PEM)</span>
                <textarea wire:model="certPem" rows="5" class="panel-input panel-mono" placeholder="-----BEGIN CERTIFICATE-----"></textarea>
            </label>
            <label class="panel-field">
                <span class="panel-label">Private key (PEM)</span>
                <textarea wire:model="keyPem" rows="5" class="panel-input panel-mono" placeholder="-----BEGIN PRIVATE KEY-----"></textarea>
            </label>
            <div class="panel-actions">
                <button type="submit" class="btn btn-primary" wire:loading.attr="disabled" @disabled(! $this->helperAvailable())>Install custom certificate</button>
            </div>
        </form>
    </section>
</div>
