<x-filament-panels::page>
    <div class="panel-stack" wire:poll.30s>
        <div class="panel-page-intro">
            <div class="panel-page-intro-text">
                <h2 class="panel-title">Backups</h2>
                <p class="panel-subtle">Create and restore local database/file backups, or mirror database dumps to Google Drive.</p>
            </div>
        </div>

        <x-panel-tabs :tabs="[
            'local' => ['label' => 'Local backups', 'description' => 'Create and restore backups on this server', 'icon' => 'heroicon-o-archive-box'],
            'google' => ['label' => 'Google Drive', 'description' => 'Mirror database dumps to Google Drive', 'icon' => 'heroicon-o-cloud-arrow-up'],
        ]" :active="$tab">

        @if ($tab === 'google')
        <section class="panel-card panel-card--padded panel-stack">
            <div>
                <h2 class="panel-title">Google Drive</h2>
                <p class="panel-text">
                    Database-only backups are uploaded to your Google Drive, one folder per database
                    inside <code>vps_database_backup</code>.
                </p>
                <p class="panel-text">
                    Only the last {{ $retentionDays }} days of backups are kept; older files are deleted automatically.
                </p>
            </div>

            @if (! $googleConfigured)
                <div class="panel-notice panel-notice--warning" role="status">
                    @if ($googleServiceAccount)
                        <h3 class="panel-notice-title">Service account folder is missing</h3>
                        <p>A service account key was found, but <code>GOOGLE_DRIVE_FOLDER_ID</code> is not set.</p>
                        <ol class="panel-notice-list">
                            <li>Create a folder in Google Drive and share it with the service account email as <strong>Editor</strong>.</li>
                            <li>Copy the folder ID from its URL and add <code>GOOGLE_DRIVE_FOLDER_ID</code> to the VPS <code>.env</code>.</li>
                        </ol>
                    @else
                        <h3 class="panel-notice-title">Google Drive is not configured yet</h3>
                        <p>The Connect button becomes available after the server's Google credentials are added.</p>
                        <ol class="panel-notice-list">
                            <li>Enable the Google Drive API and create a Web application OAuth client in Google Cloud.</li>
                            <li>Add <code>GOOGLE_DRIVE_CLIENT_ID</code> and <code>GOOGLE_DRIVE_CLIENT_SECRET</code> to the VPS <code>.env</code>.</li>
                            <li>Register this authorized redirect URI:</li>
                        </ol>
                        <code class="panel-code">{{ route('google-drive.callback') }}</code>
                        <p>Alternatively, set <code>GOOGLE_DRIVE_SERVICE_ACCOUNT_JSON</code> and <code>GOOGLE_DRIVE_FOLDER_ID</code> to back up with a service account instead of OAuth.</p>
                    @endif
                </div>
                <button type="button" disabled class="btn btn-primary btn--wide">
                    Connect with Google
                </button>
            @else
                @if (! $googleConnected)
                    <a href="{{ route('google-drive.connect') }}" class="btn btn-primary btn--wide">
                        Connect with Google
                    </a>
                @elseif ($googleServiceAccount)
                    <p class="panel-text-success">
                        Connected as {{ $googleEmail ?: 'a Google service account' }}
                    </p>
                    <p class="panel-subtle">
                        Uploads use the service account key, so this connection does not expire.
                    </p>
                @else
                    <div class="panel-row">
                        <p class="panel-text-success">
                            Connected{{ $googleEmail ? ' as '.$googleEmail : '' }}
                        </p>
                        <a href="{{ route('google-drive.connect') }}" class="btn btn-secondary">
                            Change Google account
                        </a>
                    </div>
                @endif

                @if ($googleConnected)
                    <div class="panel-row panel-row--divided">
                        <div>
                            <p class="panel-label">Automatic daily backup</p>
                            <p class="panel-subtle">
                                Runs every day at 2:00 AM in the server timezone.
                            </p>
                        </div>
                        <div class="panel-actions">
                            <label class="panel-checkbox">
                                <input type="checkbox" wire:model="dailyBackupsEnabled">
                                Enable
                            </label>
                            <button type="button"
                                    wire:click="saveSchedule"
                                    wire:loading.attr="disabled"
                                    class="btn btn-secondary">
                                Save schedule
                            </button>
                        </div>
                    </div>

                    <button type="button"
                            wire:click="requestBackup"
                            wire:loading.attr="disabled"
                            class="btn btn-primary btn--wide">
                        Back up now
                    </button>
                @endif
            @endif

            @if (session('error'))
                <p role="alert" class="panel-text-danger">{{ session('error') }}</p>
            @endif

            @if (session('success'))
                <p role="status" class="panel-text-success">{{ session('success') }}</p>
            @endif
        </section>
        @endif

        @if ($tab === 'local')
        <section class="panel-card panel-card--padded panel-stack">
            <div>
                <h2 class="panel-title">Local backups (server disk)</h2>
                <p class="panel-text">
                    Database dumps and full directory archives are stored on this server. The scheduler processes
                    queued jobs within a minute; older local backups are pruned automatically after
                    {{ (int) config('panel.backup_retention_days', 14) }} days.
                </p>
            </div>

            <div class="panel-grid-2">
                <form wire:submit="requestLocalDatabaseBackup" class="panel-stack panel-stack--tight">
                    <label class="panel-field">
                        <span class="panel-label">Database</span>
                        <select wire:model="localDatabase" class="panel-input">
                            <option value="">Select database</option>
                            @foreach ($this->databaseTargets() as $database)
                                <option value="{{ $database }}">{{ $database }}</option>
                            @endforeach
                        </select>
                    </label>
                    <div class="panel-actions">
                        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Back up database</button>
                    </div>
                </form>

                <form wire:submit="requestLocalFileBackup" class="panel-stack panel-stack--tight">
                    <label class="panel-field">
                        <span class="panel-label">Directory</span>
                        <input type="text" list="local-backup-directories" wire:model="localDirectory" class="panel-input" placeholder="/var/www/example.com">
                        <datalist id="local-backup-directories">
                            @foreach ($this->directoryTargets() as $directory)
                                <option value="{{ $directory }}"></option>
                            @endforeach
                        </datalist>
                        <span class="panel-subtle">Archive a site directory (tar.gz). Under {{ implode(', ', (array) config('panel.domain_roots', ['/var/www'])) }} or the panel directory.</span>
                    </label>
                    <div class="panel-actions">
                        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Back up files</button>
                    </div>
                </form>
            </div>
        </section>

        <section class="panel-card panel-card--padded panel-stack">
            <div class="panel-row">
                <div>
                    <h2 class="panel-title">Encrypted offsite copies (S3 / R2 / B2)</h2>
                    @if ($offsiteConfigured)
                        <p class="panel-text">
                            Finished backups are encrypted with XChaCha20-Poly1305 before upload to
                            <span class="panel-mono">{{ $offsiteBucket }}</span>. A restore drill downloads, decrypts and
                            verifies the latest offsite copy every Sunday at 4:30 AM, and a watchdog raises an alert when
                            the last successful backup is older than {{ (int) config('panel.backup_watchdog_hours', 48) }} hours.
                        </p>
                    @else
                        <p class="panel-text">
                            Offsite encrypted backups are not configured. Add <span class="panel-mono">PANEL_OFFSITE_S3_ENDPOINT</span>,
                            <span class="panel-mono">PANEL_OFFSITE_S3_BUCKET</span>, <span class="panel-mono">PANEL_OFFSITE_S3_ACCESS_KEY</span>,
                            <span class="panel-mono">PANEL_OFFSITE_S3_SECRET_KEY</span> (and optionally <span class="panel-mono">PANEL_BACKUP_ENCRYPTION_KEY</span>)
                            to the server .env, then run <span class="panel-mono">php artisan config:cache</span>.
                        </p>
                    @endif
                </div>
                @if ($offsiteConfigured)
                    <div class="panel-actions">
                        <button type="button" wire:click="runOffsiteDrill" wire:loading.attr="disabled" class="btn btn-secondary">Run restore drill</button>
                    </div>
                @endif
            </div>
        </section>

        <section class="panel-card panel-card--clip">
            <div class="panel-card-header">
                <h2 class="panel-title">Local backup history</h2>
            </div>
            <div class="panel-table-wrap">
                <table class="panel-table">
                    <thead>
                        <tr>
                            <th>Type</th>
                            <th>Target</th>
                            <th>Status</th>
                            <th>Offsite</th>
                            <th>File</th>
                            <th>Size</th>
                            <th>When</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($this->recentLocalBackups() as $backup)
                            <tr>
                                <td><span class="panel-badge">{{ $backup->type }}</span></td>
                                <td class="panel-mono panel-truncate" title="{{ $backup->target }}">{{ $backup->target }}</td>
                                <td>
                                    <span class="panel-status--{{ $backup->status }}">{{ $backup->status }}</span>
                                    @if ($backup->message)
                                        <span class="panel-table-message">{{ $backup->message }}</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($backup->offsite_status)
                                        <span class="panel-status--{{ $backup->offsite_status }}">{{ $backup->offsite_status }}</span>
                                        @if ($backup->offsite_error)
                                            <div class="panel-table-message panel-text-danger">{{ \Illuminate\Support\Str::limit($backup->offsite_error, 90) }}</div>
                                        @endif
                                        @if ($backup->offsite_uploaded_at)
                                            <div class="panel-table-message">{{ $backup->offsite_uploaded_at->diffForHumans() }}</div>
                                        @endif
                                    @else
                                        <span class="panel-subtle">—</span>
                                    @endif
                                    @if ($backup->verify_status)
                                        <div class="panel-table-message">
                                            drill: <span class="panel-status--{{ $backup->verify_status === 'passed' ? 'success' : 'failed' }}">{{ $backup->verify_status }}</span>
                                            @if ($backup->verified_at) · {{ $backup->verified_at->diffForHumans() }} @endif
                                        </div>
                                    @endif
                                </td>
                                <td>{{ $backup->file_name ?? '—' }}</td>
                                <td>{{ $backup->size_bytes ? \App\Services\Files\FileManager::humanSize($backup->size_bytes) : '—' }}</td>
                                <td>{{ $backup->created_at?->diffForHumans() }}</td>
                                <td>
                                    <div class="panel-actions">
                                        @if ($backup->status === 'success' && $backup->file_name)
                                            <a href="{{ route('admin.local-backups.download', $backup) }}" class="btn btn-secondary btn--small">Download</a>
                                            @if ($offsiteConfigured && $backup->offsite_status !== 'success')
                                                <button type="button"
                                                        wire:click="uploadLocalBackup({{ $backup->getKey() }})"
                                                        wire:loading.attr="disabled"
                                                        class="btn btn-secondary btn--small">
                                                    Upload offsite
                                                </button>
                                            @endif
                                            <button type="button"
                                                    wire:click="restoreLocalBackup({{ $backup->getKey() }})"
                                                    wire:confirm="Restore {{ $backup->file_name }}? Current data is saved as a safety backup first, then overwritten."
                                                    wire:loading.attr="disabled"
                                                    class="btn btn-secondary btn--small">
                                                Restore
                                            </button>
                                        @endif
                                        @if (! in_array($backup->status, ['requested', 'running'], true))
                                            <button type="button"
                                                    wire:click="deleteLocalBackup({{ $backup->getKey() }})"
                                                    wire:confirm="Delete this local backup file?"
                                                    class="btn btn-danger btn--small">
                                                Delete
                                            </button>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="8" class="panel-table-empty">No local backups yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        @php($restores = $this->recentRestores())
        @if ($restores->isNotEmpty())
            <section class="panel-card panel-card--clip">
                <div class="panel-card-header">
                    <h2 class="panel-title">Restore history</h2>
                </div>
                <div class="panel-table-wrap">
                    <table class="panel-table">
                        <thead>
                            <tr>
                                <th>Backup</th>
                                <th>Type</th>
                                <th>Target</th>
                                <th>Status</th>
                                <th>Requested by</th>
                                <th>Message</th>
                                <th>When</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($restores as $restore)
                                <tr>
                                    <td>{{ $restore->file_name ?? '—' }}</td>
                                    <td>{{ $restore->type }}</td>
                                    <td><span class="panel-mono">{{ $restore->target }}</span></td>
                                    <td>
                                        <span @class([
                                            'panel-badge',
                                            'panel-badge--ok' => $restore->status === 'success',
                                            'panel-badge--bad' => $restore->status === 'failed',
                                            'panel-badge--gray' => in_array($restore->status, ['requested', 'running'], true),
                                        ])>{{ $restore->status }}</span>
                                    </td>
                                    <td>{{ $restore->requested_by ?: '—' }}</td>
                                    <td class="panel-truncate" title="{{ $restore->message }}">{{ \Illuminate\Support\Str::limit((string) $restore->message, 100) ?: '—' }}</td>
                                    <td>{{ $restore->created_at?->diffForHumans() }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        @endif

        @if ($tab === 'google')
        <section class="panel-card panel-card--clip">
            <div class="panel-card-header">
                <h2 class="panel-title">Backup history</h2>
            </div>
            <div class="panel-table-wrap">
                <table class="panel-table">
                    <thead>
                        <tr>
                            <th>Requested by</th>
                            <th>Database</th>
                            <th>Status</th>
                            <th>File</th>
                            <th>Verification</th>
                            <th>When</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($this->recentBackups() as $backup)
                            <tr>
                                <td>{{ $backup->requested_by }}</td>
                                <td>{{ $backup->database_name ?? '—' }}</td>
                                <td>
                                    <span class="panel-status--{{ $backup->status }}">{{ $backup->status }}</span>
                                    @if ($backup->message)
                                        <span class="panel-table-message">{{ $backup->message }}</span>
                                    @endif
                                </td>
                                <td>{{ $backup->file_name ?? '—' }}</td>
                                <td>
                                    @if ($backup->verify_status)
                                        <span class="panel-status--{{ $backup->verify_status === 'verified' ? 'success' : 'failed' }}">
                                            {{ $backup->verify_status }}
                                        </span>
                                        @if ($backup->verify_message)
                                            <span class="panel-table-message">{{ $backup->verify_message }}</span>
                                        @endif
                                    @elseif ($backup->drive_file_id)
                                        <button type="button"
                                                wire:click="verifyBackup({{ $backup->getKey() }})"
                                                wire:loading.attr="disabled"
                                                class="btn btn-secondary btn--small">
                                            Verify restore
                                        </button>
                                    @else
                                        <span class="panel-table-message">—</span>
                                    @endif
                                </td>
                                <td>{{ $backup->created_at?->diffForHumans() }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="panel-table-empty">
                                    No backups yet.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
        @endif
        </x-panel-tabs>
    </div>
</x-filament-panels::page>
