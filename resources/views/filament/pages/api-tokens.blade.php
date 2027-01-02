<x-filament-panels::page>
    <div class="panel-stack">
        <div class="panel-page-intro">
            <div class="panel-page-intro-text">
                <h2 class="panel-title">Public REST API</h2>
                <p class="panel-subtle">
                    Scoped tokens for automation. Base URL: <code>{{ url('/api/v1') }}</code>. Send
                    <code>Authorization: Bearer &lt;token&gt;</code> or <code>X-API-Key: &lt;token&gt;</code>.
                </p>
            </div>
        </div>

        @if ($issuedToken)
            <div class="panel-notice panel-notice--success">
                <p class="panel-notice-title">API token “{{ $issuedToken['name'] }}” — copy it now, it will not be shown again</p>
                <textarea readonly rows="2" class="panel-input panel-mono">{{ $issuedToken['token'] }}</textarea>
                <div class="panel-actions">
                    <button type="button" wire:click="dismissToken" class="btn btn-secondary btn--small">Hide</button>
                </div>
            </div>
        @endif

        <div class="panel-grid-2">
            <section class="panel-card panel-card--padded panel-stack--tight">
                <div>
                    <h2 class="panel-title">Create token</h2>
                    <p class="panel-subtle">Choose only the scopes the integration needs.</p>
                </div>
                <form wire:submit="createToken" class="panel-stack--tight">
                    <label class="panel-field">
                        <span class="panel-label">Token name</span>
                        <input type="text" wire:model="newName" class="panel-input" placeholder="CI deploy / billing panel">
                        @error('newName') <span class="panel-text-danger">{{ $message }}</span> @enderror
                    </label>
                    <label class="panel-field">
                        <span class="panel-label">Expires in days (optional)</span>
                        <input type="number" min="1" max="3650" wire:model="expiresInDays" class="panel-input" placeholder="Never">
                        @error('expiresInDays') <span class="panel-text-danger">{{ $message }}</span> @enderror
                    </label>
                    <div class="panel-stack--tight">
                        <span class="panel-label">Scopes</span>
                        @foreach (\App\Models\ApiToken::SCOPES as $scope => $description)
                            <label class="panel-checkbox">
                                <input type="checkbox" wire:model="newScopes" value="{{ $scope }}">
                                <span><code>{{ $scope }}</code> — {{ $description }}</span>
                            </label>
                        @endforeach
                        @error('newScopes') <span class="panel-text-danger">{{ $message }}</span> @enderror
                    </div>
                    <div class="panel-actions">
                        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Create token</button>
                    </div>
                </form>
            </section>

            <section class="panel-card panel-card--padded panel-stack--tight">
                <div>
                    <h2 class="panel-title">Endpoints</h2>
                    <p class="panel-subtle">All endpoints return JSON and are rate-limited to 60 requests/minute per token.</p>
                </div>
                <pre class="panel-code-block panel-code-block--wrap">GET    /api/v1/status          status.read
GET    /api/v1/domains         domains.read
GET    /api/v1/domains/{domain} domains.read
POST   /api/v1/domains/{domain}/deploy  deploy.write
GET    /api/v1/domains/{domain}/dns     dns.read
POST   /api/v1/domains/{domain}/dns     dns.write
DELETE /api/v1/domains/{domain}/dns     dns.write
GET    /api/v1/domains/{domain}/ssl     domains.read
POST   /api/v1/domains/{domain}/backup  backup.write
GET    /api/v1/databases                databases.read
POST   /api/v1/databases                databases.write</pre>
            </section>
        </div>

        <section class="panel-card panel-card--clip">
            <div class="panel-card-header">
                <h2 class="panel-title">Tokens</h2>
            </div>
            <div class="panel-table-wrap">
                <table class="panel-table">
                    <thead>
                        <tr><th>Name</th><th>Prefix</th><th>Scopes</th><th>Last used</th><th>Expires</th><th></th></tr>
                    </thead>
                    <tbody>
                        @forelse ($this->tokens() as $token)
                            <tr wire:key="api-token-{{ $token->getKey() }}">
                                <td><strong>{{ $token->name }}</strong></td>
                                <td class="panel-mono">{{ $token->token_prefix }}…</td>
                                <td>
                                    @foreach ((array) $token->scopes as $scope)
                                        <span class="panel-badge panel-badge--gray">{{ $scope }}</span>
                                    @endforeach
                                </td>
                                <td>{{ $token->last_used_at?->diffForHumans() ?? 'Never' }}</td>
                                <td>{{ $token->expires_at?->toDateString() ?? 'Never' }}</td>
                                <td>
                                    <button type="button"
                                            wire:click="revokeToken({{ $token->getKey() }})"
                                            wire:confirm="Revoke API token {{ $token->name }}? Requests using it will fail immediately."
                                            class="btn btn-danger btn--small">Revoke</button>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="panel-table-empty">No API tokens yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</x-filament-panels::page>
