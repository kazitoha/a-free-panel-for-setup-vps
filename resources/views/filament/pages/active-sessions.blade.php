<x-filament-panels::page>
    <div class="panel-stack" wire:poll.30s>
        <div class="panel-page-intro">
            <div class="panel-page-intro-text">
                <h2 class="panel-title">Active sessions &amp; two-factor authentication</h2>
                <p class="panel-subtle">Every device currently signed in to the panel, with one-click sign-out and 2FA status.</p>
            </div>
        </div>

        @php($twoFactor = $this->twoFactorStatus())

        <section class="panel-card panel-card--padded panel-stack">
            <div class="panel-row">
                <div>
                    <h2 class="panel-title">Two-factor authentication (TOTP)</h2>
                    <p class="panel-text">
                        Protect your account with an authenticator app (Google Authenticator, 1Password, Authy, …).
                        Manage it from your profile; recovery codes are generated when you enable it.
                    </p>
                    <p class="panel-subtle">
                        Admins with 2FA enabled: <strong>{{ $twoFactor['enabled'] }}/{{ $twoFactor['total'] }}</strong>
                        @if ($twoFactor['enabled'] < $twoFactor['total'])
                            · <span class="panel-text-danger">{{ $twoFactor['total'] - $twoFactor['enabled'] }} admin account(s) still need 2FA</span>
                        @endif
                    </p>
                </div>
                @if ($twoFactor['profile_url'])
                    <a href="{{ $twoFactor['profile_url'] }}" class="btn btn-primary">Open profile &amp; 2FA settings</a>
                @endif
            </div>
        </section>

        <section class="panel-card panel-card--clip">
            <div class="panel-card-header">
                <div>
                    <h2 class="panel-title">Signed-in devices</h2>
                    <p class="panel-subtle">Revoking a session signs that device out on its next request.</p>
                </div>
                <div class="panel-actions">
                    <button type="button"
                            wire:click="logoutOtherDevices"
                            wire:confirm="Sign out every other device signed in to your account?"
                            class="btn btn-secondary btn--small">
                        Log out my other devices
                    </button>
                    <button type="button"
                            wire:click="logoutAllOtherSessions"
                            wire:confirm="Sign out every other session on ALL panel accounts?"
                            class="btn btn-danger btn--small">
                        Sign out all other sessions
                    </button>
                </div>
            </div>
            <div class="panel-table-wrap">
                <table class="panel-table">
                    <thead>
                        <tr>
                            <th>Device</th>
                            <th>Account</th>
                            <th>IP address</th>
                            <th>Last activity</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($this->sessions() as $session)
                            <tr wire:key="session-{{ $session->getKey() }}">
                                <td>
                                    <strong>{{ $session->deviceLabel() }}</strong>
                                    @if ($session->isCurrent())
                                        <span class="panel-badge panel-badge--ok">This device</span>
                                    @endif
                                    <div class="panel-subtle panel-truncate" title="{{ $session->user_agent }}">
                                        {{ \Illuminate\Support\Str::limit((string) $session->user_agent, 90) }}
                                    </div>
                                </td>
                                <td>{{ $session->user?->email ?? 'Unknown' }}</td>
                                <td class="panel-mono">{{ $session->ip_address ?: '—' }}</td>
                                <td>{{ $session->last_activity?->format('Y-m-d H:i') ?? '—' }} <span class="panel-subtle">({{ $this->lastSeen($session) }})</span></td>
                                <td>
                                    <button type="button"
                                            wire:click="revokeSession({{ $session->getKey() }})"
                                            wire:confirm="Sign out this device?"
                                            class="btn btn-secondary btn--small">
                                        Sign out
                                    </button>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="panel-subtle">No sessions recorded yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</x-filament-panels::page>
