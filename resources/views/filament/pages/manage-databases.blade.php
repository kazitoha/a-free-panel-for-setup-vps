<x-filament-panels::page>
    @php
        $manager = app(\App\Services\DatabaseManager::class);
        $databases = $this->databases();
        $users = $this->users();
        $editableDatabases = array_values(array_filter($databases, fn (array $db): bool => ! $db['protected']));
        $editableUsers = array_values(array_filter($users, fn (array $user): bool => ! $user['protected']));
    @endphp

    <div class="panel-stack">
        @if (! $this->available())
            <div class="panel-notice panel-notice--warning">
                <p class="panel-notice-title">MySQL admin access is not configured</p>
                <p>
                    Add <code>DB_ADMIN_USERNAME</code> and <code>DB_ADMIN_PASSWORD</code> to the server <code>.env</code>.
                    The installer creates the <code>panel_dba</code> user automatically.
                </p>
            </div>
        @endif

        <div class="panel-row panel-row--between">
            <div>
                <h2 class="panel-title">Databases &amp; users</h2>
                <p class="panel-subtle">Host: <code>127.0.0.1</code> · Panel database and system databases are protected.</p>
            </div>
            <a href="{{ $this->phpMyAdminUrl() }}" target="_blank" rel="noopener" class="btn btn-primary">
                Open phpMyAdmin
            </a>
        </div>

        @if ($credentials)
            <div class="panel-notice panel-notice--success">
                <p class="panel-notice-title">{{ $credentials['label'] }} — copy these credentials now</p>
                <p class="panel-mono">Username: {{ $credentials['user'] }}</p>
                <p class="panel-mono">Password: {{ $credentials['password'] }}</p>
                <p class="panel-mono">Host: 127.0.0.1</p>
                @if ($credentials['database'])
                    <p class="panel-mono">Database: {{ $credentials['database'] }}</p>
                @endif
                <div class="panel-actions">
                    <button type="button" wire:click="dismissCredentials" class="btn btn-secondary btn--small">Hide</button>
                </div>
            </div>
        @endif

        <div class="panel-grid-2">
            <section class="panel-card panel-card--padded panel-stack">
                <div>
                    <h3 class="panel-title">Create database</h3>
                    <p class="panel-subtle">Letters, numbers and underscores only.</p>
                </div>
                <form wire:submit="createDatabase" class="panel-form-grid">
                    <label class="panel-field panel-field--wide">
                        <span class="panel-label">Database name</span>
                        <input type="text" wire:model="newDatabase.name" class="panel-input" placeholder="my_site_db">
                    </label>
                    <label class="panel-field">
                        <span class="panel-label">Charset</span>
                        <select wire:model="newDatabase.charset" class="panel-input">
                            @foreach (array_keys(\App\Services\DatabaseManager::COLLATIONS) as $charset)
                                <option value="{{ $charset }}">{{ $charset }}</option>
                            @endforeach
                        </select>
                    </label>
                    <div class="panel-actions">
                        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Create database</button>
                    </div>
                </form>
            </section>

            <section class="panel-card panel-card--padded panel-stack">
                <div>
                    <h3 class="panel-title">Create MySQL user</h3>
                    <p class="panel-subtle">Created for both <code>localhost</code> and <code>127.0.0.1</code>. Leave password blank to generate one.</p>
                </div>
                <form wire:submit="createUser" class="panel-form-grid">
                    <label class="panel-field">
                        <span class="panel-label">Username</span>
                        <input type="text" wire:model="newUser.username" class="panel-input" placeholder="my_site_user">
                    </label>
                    <label class="panel-field">
                        <span class="panel-label">Password (optional)</span>
                        <input type="text" wire:model="newUser.password" class="panel-input" placeholder="Generate if blank">
                    </label>
                    <div class="panel-actions">
                        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Create user</button>
                    </div>
                </form>
            </section>
        </div>

        <section class="panel-card panel-card--padded panel-stack">
            <div>
                <h3 class="panel-title">Grant privileges</h3>
                <p class="panel-subtle">Give a user access to one database. Use “Revoke all” on a user row to reset privileges.</p>
            </div>
            <form wire:submit="grant" class="panel-form-grid">
                <label class="panel-field">
                    <span class="panel-label">User</span>
                    <select wire:model="grantForm.user" class="panel-input">
                        <option value="">Select user</option>
                        @foreach ($editableUsers as $user)
                            <option value="{{ $user['name'] }}">{{ $user['name'] }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="panel-field">
                    <span class="panel-label">Database</span>
                    <select wire:model="grantForm.database" class="panel-input">
                        <option value="">Select database</option>
                        @foreach ($editableDatabases as $database)
                            <option value="{{ $database['name'] }}">{{ $database['name'] }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="panel-field">
                    <span class="panel-label">Privilege</span>
                    <select wire:model="grantForm.privilege" class="panel-input">
                        @foreach (\App\Services\DatabaseManager::PRIVILEGES as $privilege)
                            <option value="{{ $privilege }}">{{ $privilege }}</option>
                        @endforeach
                    </select>
                </label>
                <div class="panel-actions" style="align-items: end;">
                    <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Grant</button>
                </div>
            </form>
        </section>

        <section class="panel-card panel-card--clip">
            <div class="panel-card-header">
                <h3 class="panel-title">Databases</h3>
            </div>
            <div class="panel-table-wrap">
                <table class="panel-table">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Charset</th>
                            <th>Tables</th>
                            <th>Size</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($databases as $database)
                            <tr>
                                <td>
                                    <span class="panel-mono">{{ $database['name'] }}</span>
                                    @if ($database['protected'])
                                        <span class="panel-badge panel-badge--gray">protected</span>
                                    @endif
                                </td>
                                <td>{{ $database['charset'] }}</td>
                                <td>{{ $database['tables'] }}</td>
                                <td>{{ $this->humanSize($database['bytes']) }}</td>
                                <td>
                                    <div class="panel-actions">
                                        <button type="button"
                                                wire:click="backupDatabase('{{ $database['name'] }}')"
                                                wire:loading.attr="disabled"
                                                class="btn btn-secondary btn--small">
                                            Backup
                                        </button>
                                        @if (! $database['protected'])
                                            <button type="button"
                                                    wire:click="dropDatabase('{{ $database['name'] }}')"
                                                    wire:confirm="Drop database {{ $database['name'] }}? All tables and data in it will be permanently deleted."
                                                    class="btn btn-danger btn--small">
                                                Drop
                                            </button>
                                        @else
                                            <span class="panel-subtle">Locked</span>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="panel-table-empty">
                                    {{ $this->available() ? 'No databases found.' : 'Configure DB_ADMIN_USERNAME to manage databases.' }}
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel-card panel-card--clip">
            <div class="panel-card-header">
                <h3 class="panel-title">MySQL users</h3>
            </div>
            <div class="panel-table-wrap">
                <table class="panel-table">
                    <thead>
                        <tr>
                            <th>User</th>
                            <th>Hosts</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($users as $user)
                            <tr>
                                <td>
                                    <span class="panel-mono">{{ $user['name'] }}</span>
                                    @if ($user['protected'])
                                        <span class="panel-badge panel-badge--gray">protected</span>
                                    @endif
                                </td>
                                <td>{{ implode(', ', $user['hosts']) }}</td>
                                <td>
                                    <div class="panel-actions">
                                        <button type="button" wire:click="$set('selectedUser', '{{ $user['name'] }}')" class="btn btn-secondary btn--small">
                                            Grants
                                        </button>
                                        @if (! $user['protected'])
                                            <button type="button" wire:click="startPassword('{{ $user['name'] }}')" class="btn btn-secondary btn--small">
                                                Change password
                                            </button>
                                            <button type="button"
                                                    wire:click="revokeAll('{{ $user['name'] }}')"
                                                    wire:confirm="Revoke all privileges from {{ $user['name'] }}?"
                                                    class="btn btn-secondary btn--small">
                                                Revoke all
                                            </button>
                                            <button type="button"
                                                    wire:click="dropUser('{{ $user['name'] }}')"
                                                    wire:confirm="Drop MySQL user {{ $user['name'] }}? This cannot be undone."
                                                    class="btn btn-danger btn--small">
                                                Drop
                                            </button>
                                        @endif
                                    </div>
                                </td>
                            </tr>

                            @if ($passwordUser === $user['name'])
                                <tr>
                                    <td colspan="3">
                                        <form wire:submit="changePassword" class="panel-form-grid">
                                            <label class="panel-field panel-field--wide">
                                                <span class="panel-label">New password for {{ $user['name'] }} (blank = generate)</span>
                                                <input type="text" wire:model="newPassword" class="panel-input">
                                            </label>
                                            <div class="panel-actions">
                                                <button type="submit" class="btn btn-primary btn--small">Save password</button>
                                                <button type="button" wire:click="cancelPassword" class="btn btn-secondary btn--small">Cancel</button>
                                            </div>
                                        </form>
                                    </td>
                                </tr>
                            @endif

                            @if ($selectedUser === $user['name'])
                                <tr>
                                    <td colspan="3">
                                        <p class="panel-label">Grants for {{ $user['name'] }}</p>
                                        <pre class="panel-code-block panel-code-block--wrap">{{ implode("\n", $this->grantsFor($user['name'])) ?: 'No grants.' }}</pre>
                                    </td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</x-filament-panels::page>
