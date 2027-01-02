<x-filament-panels::page>
    @php
        $peer = $this->peer();
        $identity = $this->ownIdentity();
        $activeInvite = $this->activeInvite();
        $connected = $peer?->isConnected() ?? false;
        $synced = $peer?->isSynced() ?? false;
        $health = $this->syncHealth($peer);
        $mysql = $peer ? $this->mysqlHealth($peer) : null;
        $approvedPermissions = \App\Services\Connect\ConnectPermissions::normalize($peer?->permissions ?? []);
        $stepOneState = $peer ? 'done' : 'current';
        $stepTwoState = $peer ? ($connected ? 'done' : 'current') : '';
        $stepThreeState = $synced ? 'done' : ($connected ? 'current' : '');
    @endphp

    <div class="panel-stack connect-page"
         wire:poll.15s="poll"
         x-data="{
             copied: null,
             copy(text, key) {
                 if (! navigator.clipboard) { return; }
                 navigator.clipboard.writeText(text).then(() => {
                     this.copied = key;
                     setTimeout(() => { if (this.copied === key) { this.copied = null; } }, 1600);
                 });
             }
         }">
        @if (! $peer)
            <section class="panel-card panel-card--padded connect-hero">
                <div class="panel-page-intro-text">
                    <h2 class="panel-title">Pair two VPS panels</h2>
                    <p class="panel-subtle">
                        Server 1 (Master) makes an invite URL and one-time key. Server 2 (Slave) enters them once.
                        Then both servers approve the same list of databases and folders to keep in sync.
                    </p>
                </div>
                <ol class="connect-steps" aria-label="Connection steps">
                    <li class="connect-step connect-step--current">
                        <span class="connect-step-number">1</span>
                        <span>Invite &amp; connect</span>
                    </li>
                    <li class="connect-step">
                        <span class="connect-step-number">2</span>
                        <span>Choose shared data</span>
                    </li>
                    <li class="connect-step">
                        <span class="connect-step-number">3</span>
                        <span>Sync starts</span>
                    </li>
                </ol>
            </section>
        @else
            <section class="panel-card panel-card--padded panel-stack--tight connect-health connect-health--{{ $health['tone'] }}">
                <div class="connect-health-main">
                    <div>
                        <p class="panel-label">Server Connect</p>
                        <h2 class="connect-health-title">{{ $health['title'] }}</h2>
                        <p class="panel-subtle">{{ $health['subtitle'] }}</p>
                    </div>
                    <div class="panel-actions connect-health-actions">
                        <span class="panel-badge {{ match ($health['tone']) {
                            'ok' => 'panel-badge--ok',
                            'warn' => 'panel-badge--warn',
                            'bad' => 'panel-badge--bad',
                            default => 'panel-badge--gray',
                        } }}">{{ $this->statusLabel() }}</span>
                        <button type="button"
                                wire:click="refreshNow"
                                wire:loading.attr="disabled"
                                class="btn btn-secondary btn--small">
                            Refresh
                        </button>
                        <button type="button"
                                wire:click="disconnect"
                                wire:confirm="Disconnect from this server? The pairing and shared-data approvals will be removed."
                                class="btn btn-danger btn--small">
                            Disconnect
                        </button>
                    </div>
                </div>

                <div class="connect-health-grid">
                    <div class="connect-stat">
                        <p class="connect-stat-label">This server</p>
                        <p class="connect-stat-value">{{ $peer->localRoleLabel() }} · {{ $identity['label'] }}</p>
                        <p class="connect-stat-detail panel-mono">{{ $identity['url'] }}</p>
                    </div>
                    <div class="connect-stat">
                        <p class="connect-stat-label">Peer server</p>
                        <p class="connect-stat-value">{{ $peer->peerRoleLabel() }} · {{ $peer->label }}</p>
                        <p class="connect-stat-detail">
                            @if ($peer->last_seen_at)
                                Last seen {{ $peer->last_seen_at->diffForHumans() }}
                            @else
                                Not contacted yet
                            @endif
                        </p>
                    </div>
                    <div class="connect-stat">
                        <p class="connect-stat-label">Shared data</p>
                        <p class="connect-stat-value">
                            {{ count($approvedPermissions['databases']) }} databases · {{ count($approvedPermissions['folders']) }} folders
                        </p>
                        <p class="connect-stat-detail">{{ $approvedPermissions['share_env'] ? '.env is shared' : '.env stays private' }}</p>
                    </div>
                    <div class="connect-stat">
                        <p class="connect-stat-label">Sync</p>
                        <p class="connect-stat-value">{{ $this->syncStatusLabel() }}</p>
                        <p class="connect-stat-detail">
                            @if ($peer->sync_status === 'failed' && $peer->sync_error)
                                {{ \Illuminate\Support\Str::limit($peer->sync_error, 140) }}
                            @elseif ($peer->sync_finished_at)
                                Completed {{ $peer->sync_finished_at->diffForHumans() }}
                            @else
                                Scheduler checks every minute
                            @endif
                        </p>
                    </div>
                    @if ($mysql !== null)
                        <div class="connect-stat">
                            <p class="connect-stat-label">Database</p>
                            <p class="connect-stat-value">{{ $mysql['label'] }}</p>
                            <p class="connect-stat-detail">{{ $mysql['detail'] }}</p>
                        </div>
                    @endif
                </div>

                @if (! $synced)
                    <ol class="connect-steps" aria-label="Connection steps">
                        <li class="connect-step connect-step--{{ $stepOneState }}">
                            <span class="connect-step-number">1</span>
                            <span>Invite &amp; connect</span>
                        </li>
                        <li class="connect-step connect-step--{{ $stepTwoState }}">
                            <span class="connect-step-number">2</span>
                            <span>Choose shared data</span>
                        </li>
                        <li class="connect-step connect-step--{{ $stepThreeState }}">
                            <span class="connect-step-number">3</span>
                            <span>Sync starts</span>
                        </li>
                    </ol>
                @endif

                @if ($peer->last_error)
                    <div class="panel-notice panel-notice--warning" role="status">
                        <p class="panel-notice-title">Peer sync notice</p>
                        <p>{{ $peer->last_error }}</p>
                    </div>
                @endif
            </section>
        @endif

        <x-panel-tabs :tabs="[
            'pairing' => ['label' => 'Pairing & sync', 'description' => 'Pair servers and manage replication sync', 'icon' => 'heroicon-o-link'],
            'activity' => ['label' => 'Connection activity', 'description' => 'Recent sync and connection events', 'icon' => 'heroicon-o-clock'],
        ]" :active="$tab">

        @if ($tab === 'pairing')
            @if (! $peer)
                <div class="panel-grid-2">
                    <section class="panel-card panel-card--padded panel-stack--tight">
                        <div>
                            <h2 class="panel-title">Add 2nd server</h2>
                            <p class="panel-subtle">You are on Server 1. Generate an invite and enter it on the other server.</p>
                        </div>

                        @if ($this->inviteKey !== null)
                            <div class="panel-notice panel-notice--success">
                                <p class="panel-notice-title">Invite ready — the key is shown only once</p>
                                <div>
                                    <p class="panel-label">Server URL</p>
                                    <div class="connect-copy-row">
                                        <code class="panel-code connect-copy-value"
                                              title="Click to copy"
                                              x-on:click="copy({{ \Illuminate\Support\Js::from($identity['url']) }}, 'invite-url')">{{ $identity['url'] }}</code>
                                        <button type="button"
                                                class="btn btn-secondary btn--small"
                                                x-on:click="copy({{ \Illuminate\Support\Js::from($identity['url']) }}, 'invite-url')">
                                            <span x-text="copied === 'invite-url' ? 'Copied!' : 'Copy'">Copy</span>
                                        </button>
                                    </div>
                                </div>
                                <div>
                                    <p class="panel-label">Connect key</p>
                                    <div class="connect-copy-row">
                                        <code class="panel-code connect-copy-value"
                                              title="Click to copy"
                                              x-on:click="copy({{ \Illuminate\Support\Js::from($this->inviteKey) }}, 'invite-key')">{{ $this->inviteKey }}</code>
                                        <button type="button"
                                                class="btn btn-secondary btn--small"
                                                x-on:click="copy({{ \Illuminate\Support\Js::from($this->inviteKey) }}, 'invite-key')">
                                            <span x-text="copied === 'invite-key' ? 'Copied!' : 'Copy'">Copy</span>
                                        </button>
                                    </div>
                                </div>
                                <p class="panel-subtle">Expires: {{ $this->inviteExpiresAt ?? '—' }}</p>
                                <p class="panel-subtle">
                                    On the other VPS open <strong>Connect</strong> → <strong>Connect 1st server</strong> and paste
                                    this URL and key.
                                </p>
                            </div>
                        @elseif ($activeInvite)
                            <div class="panel-notice panel-notice--warning">
                                <p class="panel-notice-title">An invite is active</p>
                                <p>
                                    The key was shown when it was generated and cannot be displayed again.
                                    Expires: {{ $activeInvite->expires_at?->toDateTimeString() }}.
                                </p>
                            </div>
                        @else
                            <p class="panel-subtle">No active invite. Generate one and share it with the other server's admin.</p>
                        @endif

                        <div class="panel-actions">
                            <button type="button"
                                    wire:click="createInvite"
                                    wire:loading.attr="disabled"
                                    class="btn btn-primary">
                                {{ $activeInvite ? 'Generate new invite' : 'Generate invite' }}
                            </button>
                            @if ($activeInvite)
                                <button type="button"
                                        wire:click="revokeInvite"
                                        wire:loading.attr="disabled"
                                        class="btn btn-secondary">
                                    Revoke invite
                                </button>
                            @endif
                        </div>

                        <div>
                            <p class="panel-label">This server's URL</p>
                            <div class="connect-copy-row">
                                <span class="panel-mono connect-copy-value">{{ $identity['url'] }}</span>
                                <button type="button"
                                        class="btn btn-secondary btn--small"
                                        x-on:click="copy({{ \Illuminate\Support\Js::from($identity['url']) }}, 'own-url')">
                                    <span x-text="copied === 'own-url' ? 'Copied!' : 'Copy'">Copy</span>
                                </button>
                            </div>
                        </div>
                    </section>

                    <section class="panel-card panel-card--padded panel-stack--tight">
                        <div>
                            <h2 class="panel-title">Connect 1st server</h2>
                            <p class="panel-subtle">You are on Server 2. Enter the URL and key generated by Server 1.</p>
                        </div>

                        <form wire:submit="connect" class="panel-stack--tight">
                            <label class="panel-field">
                                <span class="panel-label">Server 1 URL</span>
                                <input type="text"
                                       wire:model="peerUrlInput"
                                       class="panel-input"
                                       placeholder="https://panel1.example.com"
                                       autocomplete="off">
                            </label>
                            @error('peerUrlInput')
                                <p class="panel-text-danger">{{ $message }}</p>
                            @enderror

                            <label class="panel-field">
                                <span class="panel-label">Connect key</span>
                                <input type="text"
                                       wire:model="peerKeyInput"
                                       class="panel-input panel-mono"
                                       placeholder="XXXX-XXXX-XXXX-XXXX"
                                       autocomplete="off">
                            </label>
                            @error('peerKeyInput')
                                <p class="panel-text-danger">{{ $message }}</p>
                            @enderror

                            @if ($this->connectError)
                                <div class="panel-notice panel-notice--danger" role="alert">
                                    <p class="panel-notice-title">Connection failed</p>
                                    <p>{{ $this->connectError }}</p>
                                </div>
                            @endif

                            <div class="panel-actions">
                                <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Connect</button>
                            </div>
                        </form>

                        <p class="panel-subtle">
                            This server's URL: <span class="panel-mono">{{ $identity['url'] }}</span>
                        </p>
                        <p class="panel-subtle">
                            This server: {{ $identity['label'] }} · ID <span class="panel-mono">{{ $identity['id'] }}</span>
                        </p>
                    </section>
                </div>
            @elseif (! $connected)
                <section class="panel-card panel-card--padded panel-stack--tight">
                    <div>
                        <h2 class="panel-title">Data sharing permission</h2>
                        <p class="panel-subtle">Choose what Server 1 shares with Server 2. Both servers must approve exactly the same selection.</p>
                    </div>

                    <p class="panel-subtle">
                        Role plan: <strong>Server 1 = MySQL master</strong> · <strong>Server 2 = MySQL replica</strong> ·
                        selected folders sync with Syncthing.
                    </p>

                    <div class="panel-notice panel-notice--info" role="status">
                        <p class="panel-notice-title">Two clicks to finish the pairing</p>
                        <p>
                            Approve the selection on <strong>this</strong> server, then open
                            <span class="panel-mono">{{ $peer->url }}</span>
                            ({{ $peer->peerRoleLabel() }}) and approve the same selection there. You do not need to refresh this page — it updates automatically.
                        </p>
                    </div>

                    @if ($peer->permissionsConflict())
                        <div class="panel-notice panel-notice--danger" role="status">
                            <p class="panel-notice-title">Selections differ</p>
                            <p>The other server approved a different selection. Adjust your selection and approve again so both match.</p>
                        </div>
                    @endif

                    @include('filament.pages.partials.connect-selection', [
                        'sourceDatabases' => $this->sourceDatabases(),
                        'sourceFolders' => $this->sourceFolders(),
                    ])

                    <div class="panel-notice panel-notice--warning" role="status">
                        <p class="panel-notice-title">Before you confirm</p>
                        <p>
                            When the sync plan is applied, Server 2's copies of the selected databases and folders will be
                            replaced by Server 1's data. Keep backups on the second server.
                        </p>
                    </div>

                    @if ($this->approvalError)
                        <div class="panel-notice panel-notice--danger" role="alert">
                            <p class="panel-notice-title">Could not approve</p>
                            <p>{{ $this->approvalError }}</p>
                        </div>
                    @endif

                    @if ($peer->approvedLocally())
                        <div class="panel-notice panel-notice--info" role="status">
                            <p class="panel-notice-title">Your approval is saved</p>
                            <p>
                                Approved {{ $peer->local_approved_at?->toDateTimeString() }}.
                                @if ($peer->approvedByPeer())
                                    The other server also approved — waiting for the selections to match.
                                @else
                                    Waiting for the other server to confirm the same selection.
                                @endif
                            </p>
                        </div>
                    @elseif ($peer->approvedByPeer())
                        <div class="panel-notice panel-notice--info" role="status">
                            <p class="panel-notice-title">The other server approved</p>
                            <p>{{ $peer->label }} approved its selection. Confirm the same set below.</p>
                        </div>
                    @endif

                    <div class="panel-actions">
                        <button type="button"
                                wire:click="approve"
                                wire:loading.attr="disabled"
                                class="btn btn-primary">
                            {{ $peer->approvedLocally() ? 'Update approval' : 'Approve & share' }}
                        </button>
                    </div>
                </section>
            @else
                <section class="panel-card panel-card--padded panel-stack--tight">
                    <div class="panel-row">
                        <div>
                            <h2 class="panel-title">Data sync</h2>
                            <p class="panel-subtle">
                                MySQL master–slave replication and Syncthing folders are applied by the server scheduler within a minute.
                            </p>
                        </div>
                        <div class="panel-actions">
                            <span class="panel-badge {{ $this->syncStatusBadgeClass() }}">{{ $this->syncStatusLabel() }}</span>
                            @if ($this->canRetrySync())
                                <button type="button"
                                        wire:click="retrySync"
                                        wire:loading.attr="disabled"
                                        class="btn btn-primary btn--small">
                                    Retry sync
                                </button>
                            @endif
                        </div>
                    </div>

                    @if ($peer->sync_error)
                        <div class="panel-notice {{ $peer->sync_status === 'failed' ? 'panel-notice--danger' : 'panel-notice--warning' }}" role="status">
                            <p class="panel-notice-title">{{ $peer->sync_status === 'failed' ? 'Sync error' : 'Sync status' }}</p>
                            <p>{{ $peer->sync_error }}</p>
                        </div>
                    @endif

                    <div class="panel-list">
                        @foreach ($this->syncStepRows() as $step)
                            <div class="panel-list-row" wire:key="connect-sync-{{ $step['key'] }}">
                                <div class="fm-grow">
                                    <p class="panel-text">{{ $step['label'] }}</p>
                                    @if ($step['message'])
                                        <p class="panel-subtle">{{ $step['message'] }}</p>
                                    @endif
                                </div>
                                <span class="panel-badge {{ match ($step['status']) {
                                    'done' => 'panel-badge--ok',
                                    'failed' => 'panel-badge--bad',
                                    'running' => 'panel-badge--warn',
                                    default => 'panel-badge--gray',
                                } }}">
                                    {{ ucfirst($step['status']) }}
                                </span>
                            </div>
                        @endforeach
                        @if ($peer->peer_sync_status)
                            <div class="panel-list-row" wire:key="connect-sync-peer">
                                <div class="fm-grow">
                                    <p class="panel-text">{{ $peer->peerRoleLabel() }} sync status</p>
                                    @if ($peer->peer_sync_error)
                                        <p class="panel-subtle">{{ $peer->peer_sync_error }}</p>
                                    @endif
                                </div>
                                <span class="panel-badge {{ match ($peer->peer_sync_status) {
                                    'synced' => 'panel-badge--ok',
                                    'failed' => 'panel-badge--bad',
                                    'applying', 'waiting' => 'panel-badge--warn',
                                    default => 'panel-badge--gray',
                                } }}">
                                    {{ $this->peerSyncStatusLabel() }}
                                </span>
                            </div>
                        @endif
                    </div>

                    @if ($peer->sync_status === 'synced' && $peer->sync_finished_at)
                        <p class="panel-subtle">Completed {{ $peer->sync_finished_at->toDateTimeString() }}.</p>
                    @endif
                </section>

                @if ($this->hasUnsharedItems())
                    @php
                        $unsharedDatabases = $this->unsharedDatabases();
                        $unsharedFolders = $this->unsharedFolders();
                        $localOnlyDatabases = $this->localOnlyDatabases();
                        $localOnlyFolders = $this->localOnlyFolders();
                    @endphp

                    <section class="panel-card panel-card--padded panel-stack--tight connect-unsynced">
                        <div>
                            <h2 class="panel-title">Not syncing yet</h2>
                            <p class="panel-subtle">
                                Only approved items are copied from Server 1 to Server 2. Add a new item below, then approve the same selection on the other server.
                            </p>
                        </div>

                        @if ($unsharedDatabases !== [] || $unsharedFolders !== [])
                            <div class="connect-unsynced-grid">
                                @if ($unsharedDatabases !== [])
                                    <div class="connect-unsynced-group">
                                        <h3 class="panel-label">Databases on Server 1 not shared</h3>
                                        <div class="connect-unsynced-list">
                                            @foreach ($unsharedDatabases as $database)
                                                <div class="connect-unsynced-item" wire:key="unshared-db-{{ $database }}">
                                                    <span class="connect-unsynced-name panel-mono">{{ $database }}</span>
                                                    <button type="button"
                                                            wire:click="addSharedItem('databases', {{ \Illuminate\Support\Js::from($database) }})"
                                                            wire:loading.attr="disabled"
                                                            class="btn btn-primary btn--small">
                                                        Add to sync
                                                    </button>
                                                </div>
                                            @endforeach
                                        </div>
                                    </div>
                                @endif

                                @if ($unsharedFolders !== [])
                                    <div class="connect-unsynced-group">
                                        <h3 class="panel-label">Folders on Server 1 not shared</h3>
                                        <div class="connect-unsynced-list">
                                            @foreach ($unsharedFolders as $folder)
                                                <div class="connect-unsynced-item" wire:key="unshared-folder-{{ md5($folder) }}">
                                                    <span class="connect-unsynced-name panel-mono">{{ $folder }}</span>
                                                    <button type="button"
                                                            wire:click="addSharedItem('folders', {{ \Illuminate\Support\Js::from($folder) }})"
                                                            wire:loading.attr="disabled"
                                                            class="btn btn-primary btn--small">
                                                        Add to sync
                                                    </button>
                                                </div>
                                            @endforeach
                                        </div>
                                    </div>
                                @endif
                            </div>
                        @endif

                        @if ($localOnlyDatabases !== [] || $localOnlyFolders !== [])
                            <div class="panel-notice panel-notice--warning" role="status">
                                <p class="panel-notice-title">Only on Server 2 (this server) — cannot be added from here</p>
                                <p>
                                    Server Connect copies from Server 1 to Server 2, so these items are not synced.
                                    To include them, create or copy them on Server 1 first.
                                </p>
                                <ul class="panel-notice-list">
                                    @foreach ($localOnlyDatabases as $database)
                                        <li>Database: <span class="panel-mono">{{ $database }}</span></li>
                                    @endforeach
                                    @foreach ($localOnlyFolders as $folder)
                                        <li>Folder: <span class="panel-mono">{{ $folder }}</span></li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    </section>
                @endif

                <section class="panel-card panel-card--padded panel-stack--tight">
                    <details class="connect-manage">
                        <summary>Add or remove shared items</summary>
                        <div class="connect-manage-body">
                            <p class="panel-subtle">
                                Changes run the sync plan again. Existing selected databases are refreshed from Server 1
                                (a backup of the old data is kept on Server 2).
                            </p>

                            @if ($peer->permissionsConflict())
                                <div class="panel-notice panel-notice--danger" role="status">
                                    <p class="panel-notice-title">Selections differ</p>
                                    <p>The other server approved a different selection. Adjust your selection and approve again so both match.</p>
                                </div>
                            @endif

                            @include('filament.pages.partials.connect-selection', [
                                'sourceDatabases' => $this->sourceDatabases(),
                                'sourceFolders' => $this->sourceFolders(),
                            ])

                            @if ($this->approvalError)
                                <div class="panel-notice panel-notice--danger" role="alert">
                                    <p class="panel-notice-title">Could not update shared data</p>
                                    <p>{{ $this->approvalError }}</p>
                                </div>
                            @endif

                            @if ($peer->approvedLocally() && ! $peer->approvedByPeer())
                                <p class="panel-subtle">Approve the same selection on {{ $peer->label }} to apply the change.</p>
                            @elseif ($peer->approvedByPeer() && ! $peer->approvedLocally())
                                <p class="panel-subtle">{{ $peer->label }} changed its selection. Approve the same set here to apply it.</p>
                            @endif

                            <div class="panel-actions">
                                <button type="button"
                                        wire:click="approve"
                                        wire:confirm="Update the shared selection and run sync again?"
                                        wire:loading.attr="disabled"
                                        class="btn btn-primary">
                                    Update shared selection
                                </button>
                            </div>
                        </div>
                    </details>
                </section>

                <section class="panel-card panel-card--padded panel-stack--tight">
                    <div>
                        <h2 class="panel-title">Approved data sharing</h2>
                        <p class="panel-subtle">
                            Both servers confirmed this exact set{{ $peer->connected_at ? ' on '.$peer->connected_at->toDateTimeString() : '' }}.
                        </p>
                    </div>

                    @php $approved = is_array($peer->permissions) ? $peer->permissions : []; @endphp

                    <div class="panel-list">
                        <div class="panel-list-row">
                            <span class="panel-label">Databases</span>
                            <span class="panel-value">{{ ! empty($approved['databases']) ? implode(', ', (array) $approved['databases']) : 'None' }}</span>
                        </div>
                        <div class="panel-list-row">
                            <span class="panel-label">Folders</span>
                            <span class="panel-value">{{ ! empty($approved['folders']) ? implode(', ', (array) $approved['folders']) : 'None' }}</span>
                        </div>
                        <div class="panel-list-row">
                            <span class="panel-label">Share .env / config</span>
                            <span class="panel-value">{{ ! empty($approved['share_env']) ? 'Yes' : 'No' }}</span>
                        </div>
                        <div class="panel-list-row">
                            <span class="panel-label">Sync plan</span>
                            <span class="panel-value">Server 1 = MySQL master · Server 2 = MySQL replica · Syncthing for folders</span>
                        </div>
                    </div>
                </section>
            @endif
        @endif

        @if ($tab === 'activity')
            @php $events = $this->recentEvents(); @endphp

            <section class="panel-card panel-card--padded panel-stack--tight">
                <div>
                    <h2 class="panel-title">Connection activity</h2>
                    <p class="panel-subtle">Recent pairing, approval and connection events from the activity log.</p>
                </div>

                @if ($events->isEmpty())
                    <p class="panel-subtle">No connection activity yet.</p>
                @else
                    <div class="panel-list">
                        @foreach ($events as $event)
                            <div class="panel-list-row" wire:key="connect-event-{{ $event->getKey() }}">
                                <div class="fm-grow">
                                    <p class="panel-text">{{ $event->description }}</p>
                                    <p class="panel-subtle">{{ $event->actor }} · {{ $event->created_at?->toDateTimeString() }}</p>
                                </div>
                                <span class="panel-badge panel-badge--gray">{{ $event->label() }}</span>
                            </div>
                        @endforeach
                    </div>
                @endif
            </section>
        @endif
        </x-panel-tabs>
    </div>
</x-filament-panels::page>
