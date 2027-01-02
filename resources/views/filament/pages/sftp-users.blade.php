<x-filament-panels::page>
    <div class="panel-stack">
        <div class="panel-page-intro">
            <div class="panel-page-intro-text">
                <h2 class="panel-title">SFTP users</h2>
                <p class="panel-subtle">
                    SFTP-only chrooted accounts. Each user gets a private <code>/var/sftp/&lt;username&gt;/files</code> directory and can sign in with any SFTP client on port 22.
                </p>
            </div>
        </div>

        @if (! $this->available())
            <div class="panel-notice panel-notice--warning">
                <p class="panel-notice-title">panel-sftp helper is not installed</p>
                <p>Run <code>sudo panel-deploy</code> once on the server to sync the helper and its sudoers rule, then try again.</p>
            </div>
        @endif

        @if ($error)
            <div class="panel-notice panel-notice--danger">
                <p class="panel-notice-title">SFTP error</p>
                <p>{{ $error }}</p>
            </div>
        @endif

        @if ($credentials)
            <div class="panel-notice panel-notice--success">
                <p class="panel-notice-title">SFTP credentials for {{ $credentials['username'] }} — copy now</p>
                <p class="panel-mono">Host: {{ request()->getHost() }} · Port: 22 · Username: {{ $credentials['username'] }}</p>
                <p class="panel-mono">Password: {{ $credentials['password'] }}</p>
                <p class="panel-subtle">Remote path: /files</p>
                <div class="panel-actions">
                    <button type="button" wire:click="dismissCredentials" class="btn btn-secondary btn--small">Hide</button>
                </div>
            </div>
        @endif

        <section class="panel-card panel-card--padded panel-stack">
            <div>
                <h3 class="panel-title">Create SFTP user</h3>
                <p class="panel-subtle">Leave the password blank to generate one (shown once).</p>
            </div>
            <form wire:submit="createUser" class="panel-form-grid">
                <label class="panel-field">
                    <span class="panel-label">Username</span>
                    <input type="text" wire:model="username" class="panel-input" placeholder="deployer">
                    @error('username') <span class="panel-text-danger">{{ $message }}</span> @enderror
                </label>
                <label class="panel-field">
                    <span class="panel-label">Password (optional)</span>
                    <input type="text" wire:model="password" class="panel-input" placeholder="Generate if blank">
                    @error('password') <span class="panel-text-danger">{{ $message }}</span> @enderror
                </label>
                <label class="panel-field">
                    <span class="panel-label">Related domain (optional)</span>
                    <select wire:model="domainId" class="panel-input">
                        <option value="">None</option>
                        @foreach ($this->domains() as $domain)
                            <option value="{{ $domain->getKey() }}">{{ $domain->domain }}</option>
                        @endforeach
                    </select>
                </label>
                <div class="panel-actions">
                    <button type="submit" class="btn btn-primary" wire:loading.attr="disabled" @disabled(! $this->available())>Create SFTP user</button>
                </div>
            </form>
        </section>

        <section class="panel-card panel-card--clip">
            <div class="panel-card-header">
                <h3 class="panel-title">SFTP accounts</h3>
            </div>
            <div class="panel-table-wrap">
                <table class="panel-table">
                    <thead>
                        <tr><th>Username</th><th>Domain</th><th>Home</th><th>Status</th><th>Password changed</th><th></th></tr>
                    </thead>
                    <tbody>
                        @forelse ($this->users() as $user)
                            <tr wire:key="sftp-{{ $user->getKey() }}">
                                <td><span class="panel-mono">{{ $user->username }}</span></td>
                                <td>{{ $user->domain?->domain ?? '—' }}</td>
                                <td class="panel-mono">{{ $user->home_path }}/files</td>
                                <td>
                                    <span @class(['panel-badge', 'panel-badge--ok' => $user->is_enabled, 'panel-badge--gray' => ! $user->is_enabled])>
                                        {{ $user->is_enabled ? 'enabled' : 'disabled' }}
                                    </span>
                                </td>
                                <td>{{ $user->password_changed_at?->diffForHumans() ?? '—' }}</td>
                                <td>
                                    <div class="panel-actions">
                                        <button type="button" wire:click="resetPassword({{ $user->getKey() }})" wire:confirm="Reset the password for {{ $user->username }}?" class="btn btn-secondary btn--small" @disabled(! $this->available())>Reset password</button>
                                        <button type="button" wire:click="toggleUser({{ $user->getKey() }})" class="btn btn-secondary btn--small" @disabled(! $this->available())>{{ $user->is_enabled ? 'Disable' : 'Enable' }}</button>
                                        <button type="button" wire:click="deleteUser({{ $user->getKey() }})" wire:confirm="Delete SFTP user {{ $user->username }} and their home directory?" class="btn btn-danger btn--small" @disabled(! $this->available())>Delete</button>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="panel-table-empty">No SFTP users yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</x-filament-panels::page>
