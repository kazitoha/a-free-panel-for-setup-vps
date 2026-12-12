<x-filament-panels::page>
    <div class="panel-stack" wire:poll.30s>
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
    </div>
</x-filament-panels::page>
