<x-filament-panels::page>
    <div class="panel-stack">
        <div class="panel-page-intro">
            <div class="panel-page-intro-text">
                <h2 class="panel-title">PostgreSQL databases</h2>
                <p class="panel-subtle">Manage PostgreSQL databases and roles on this server alongside MySQL.</p>
            </div>
        </div>

        @if (! $this->manager()->available())
            <div class="panel-notice panel-notice--warning">
                <p class="panel-notice-title">PostgreSQL admin access is not configured</p>
                <p>Install PostgreSQL from the Setup page, or add <code>DB_PGSQL_ADMIN_USERNAME</code>, <code>DB_PGSQL_ADMIN_PASSWORD</code> (and optional <code>DB_PGSQL_ADMIN_HOST</code>/<code>DB_PGSQL_ADMIN_PORT</code>) to the server <code>.env</code>, then run <code>php artisan config:cache</code>.</p>
            </div>
        @elseif (! $this->connected())
            <div class="panel-notice panel-notice--danger">
                <p class="panel-notice-title">Could not connect to PostgreSQL</p>
                <p>Check the service (<code>systemctl status postgresql</code>) and the <code>DB_PGSQL_ADMIN_*</code> credentials.</p>
            </div>
        @else
            @if ($error)
                <div class="panel-notice panel-notice--danger"><p>{{ $error }}</p></div>
            @endif

            @if ($credentials)
                <div class="panel-notice panel-notice--success">
                    <p class="panel-notice-title">{{ $credentials['label'] }} — copy now</p>
                    <p class="panel-mono">Role: {{ $credentials['user'] }}</p>
                    <p class="panel-mono">Password: {{ $credentials['password'] }}</p>
                    <p class="panel-mono">Host: 127.0.0.1 · Port: {{ config('database.connections.pgsql_admin.port', 5432) }}</p>
                    <div class="panel-actions">
                        <button type="button" wire:click="dismissCredentials" class="btn btn-secondary btn--small">Hide</button>
                    </div>
                </div>
            @endif

            <div class="panel-grid-2">
                <section class="panel-card panel-card--padded panel-stack--tight">
                    <div>
                        <h3 class="panel-title">Create database</h3>
                        <p class="panel-subtle">Letters, numbers and underscores only.</p>
                    </div>
                    <form wire:submit="createDatabase" class="panel-form-grid">
                        <label class="panel-field">
                            <span class="panel-label">Database name</span>
                            <input type="text" wire:model="databaseName" class="panel-input" placeholder="my_site_db">
                        </label>
                        <label class="panel-field">
                            <span class="panel-label">Owner role (optional)</span>
                            <input type="text" wire:model="databaseOwner" class="panel-input" placeholder="my_role">
                        </label>
                        <div class="panel-actions">
                            <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Create database</button>
                        </div>
                    </form>
                </section>

                <section class="panel-card panel-card--padded panel-stack--tight">
                    <div>
                        <h3 class="panel-title">Create role</h3>
                        <p class="panel-subtle">Login role with password. Leave password blank to generate one.</p>
                    </div>
                    <form wire:submit="createUser" class="panel-form-grid">
                        <label class="panel-field">
                            <span class="panel-label">Role name</span>
                            <input type="text" wire:model="userName" class="panel-input" placeholder="my_role">
                        </label>
                        <label class="panel-field">
                            <span class="panel-label">Password (optional)</span>
                            <input type="text" wire:model="userPassword" class="panel-input" placeholder="Generate if blank">
                        </label>
                        <div class="panel-actions">
                            <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Create role</button>
                        </div>
                    </form>
                </section>
            </div>

            <section class="panel-card panel-card--padded panel-stack--tight">
                <div>
                    <h3 class="panel-title">Grant privileges</h3>
                    <p class="panel-subtle">Grants ALL PRIVILEGES on the database to the role.</p>
                </div>
                <form wire:submit="grant" class="panel-form-grid">
                    <label class="panel-field">
                        <span class="panel-label">Role</span>
                        <select wire:model="grantForm.grant_user" class="panel-input">
                            <option value="">Select role</option>
                            @foreach ($this->users() as $user)
                                @if (! $user['protected'])
                                    <option value="{{ $user['name'] }}">{{ $user['name'] }}</option>
                                @endif
                            @endforeach
                        </select>
                    </label>
                    <label class="panel-field">
                        <span class="panel-label">Database</span>
                        <select wire:model="grantForm.grant_database" class="panel-input">
                            <option value="">Select database</option>
                            @foreach ($this->databases() as $database)
                                @if (! $database['protected'])
                                    <option value="{{ $database['name'] }}">{{ $database['name'] }}</option>
                                @endif
                            @endforeach
                        </select>
                    </label>
                    <div class="panel-actions panel-actions--end">
                        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Grant</button>
                    </div>
                </form>
            </section>

            <section class="panel-card panel-card--clip">
                <div class="panel-card-header"><h3 class="panel-title">Databases</h3></div>
                <div class="panel-table-wrap">
                    <table class="panel-table">
                        <thead><tr><th>Name</th><th>Owner</th><th>Size</th><th></th></tr></thead>
                        <tbody>
                            @forelse ($this->databases() as $database)
                                <tr>
                                    <td>
                                        <span class="panel-mono">{{ $database['name'] }}</span>
                                        @if ($database['protected'])<span class="panel-badge panel-badge--gray">protected</span>@endif
                                    </td>
                                    <td>{{ $database['owner'] }}</td>
                                    <td>{{ $this->humanBytes($database['bytes']) }}</td>
                                    <td>
                                        @if (! $database['protected'])
                                            <button type="button" wire:click="dropDatabase('{{ $database['name'] }}')" wire:confirm="Drop PostgreSQL database {{ $database['name'] }}?" class="btn btn-danger btn--small">Drop</button>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="panel-table-empty">No databases yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="panel-card panel-card--clip">
                <div class="panel-card-header"><h3 class="panel-title">Roles</h3></div>
                <div class="panel-table-wrap">
                    <table class="panel-table">
                        <thead><tr><th>Role</th><th>Can login</th><th></th></tr></thead>
                        <tbody>
                            @forelse ($this->users() as $user)
                                <tr>
                                    <td>
                                        <span class="panel-mono">{{ $user['name'] }}</span>
                                        @if ($user['protected'])<span class="panel-badge panel-badge--gray">protected</span>@endif
                                    </td>
                                    <td>{{ $user['can_login'] ? 'yes' : 'no' }}</td>
                                    <td>
                                        @if (! $user['protected'])
                                            <div class="panel-actions">
                                                <button type="button" wire:click="resetPassword('{{ $user['name'] }}')" class="btn btn-secondary btn--small">Reset password</button>
                                                <button type="button" wire:click="dropUser('{{ $user['name'] }}')" wire:confirm="Drop PostgreSQL role {{ $user['name'] }}?" class="btn btn-danger btn--small">Drop</button>
                                            </div>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="panel-table-empty">No roles yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    </div>
</x-filament-panels::page>
