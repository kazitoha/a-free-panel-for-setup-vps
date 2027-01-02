<div class="panel-stack">
    @if ($error)
        <div class="panel-notice panel-notice--danger">
            <p class="panel-notice-title">Site backup error</p>
            <p>{{ $error }}</p>
        </div>
    @endif

    <section class="panel-card panel-card--padded panel-stack--tight">
        <div class="panel-row panel-row--between">
            <div>
                <h3 class="panel-title">Site backups · {{ $domain->domain }}</h3>
                <p class="panel-subtle">
                    One archive with the site files{{ filled($domain->database_name) ? ', database '.$domain->database_name : '' }} and the generated Caddy block.
                    Backups run from the scheduler within a minute.
                </p>
            </div>
            <div class="panel-actions">
                <button type="button" wire:click="createBackup" wire:loading.attr="disabled" class="btn btn-primary btn--small">Create backup</button>
            </div>
        </div>
    </section>

    <section class="panel-card panel-card--clip">
        <div class="panel-card-header">
            <h3 class="panel-title">Backup history</h3>
        </div>
        <div class="panel-table-wrap">
            <table class="panel-table">
                <thead>
                    <tr>
                        <th>Status</th>
                        <th>Files</th>
                        <th>Database</th>
                        <th>Size</th>
                        <th>Created</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($backups as $backup)
                        <tr wire:key="db-{{ $backup->getKey() }}">
                            <td>
                                <span @class([
                                    'panel-badge',
                                    'panel-badge--ok' => $backup->status === 'success',
                                    'panel-badge--warn' => in_array($backup->status, ['requested', 'running'], true),
                                    'panel-badge--danger' => $backup->status === 'failed',
                                ])>{{ $backup->status }}</span>
                                @if ($backup->restore_status)
                                    <br>
                                    <span @class([
                                        'panel-badge',
                                        'panel-badge--ok' => $backup->restore_status === 'success',
                                        'panel-badge--warn' => in_array($backup->restore_status, ['requested', 'running'], true),
                                        'panel-badge--danger' => $backup->restore_status === 'failed',
                                    ])>restore: {{ $backup->restore_status }}</span>
                                @endif
                            </td>
                            <td>{{ $backup->includes_files ? 'included' : '—' }}</td>
                            <td>{{ $backup->includes_database ? 'included' : '—' }}</td>
                            <td>{{ $this->humanBytes($backup->size_bytes) }}</td>
                            <td>
                                {{ $backup->created_at?->diffForHumans() ?? '—' }}
                                @if ($backup->message)
                                    <br><span class="panel-subtle">{{ $backup->message }}</span>
                                @endif
                                @if ($backup->restore_message)
                                    <br><span class="panel-subtle">{{ $backup->restore_message }}</span>
                                @endif
                            </td>
                            <td>
                                <div class="panel-actions">
                                    @if ($backup->status === 'success')
                                        <a href="{{ route('admin.domain-backups.download', $backup) }}" class="btn btn-secondary btn--small">Download</a>
                                        <button type="button"
                                                wire:click="restoreBackup({{ $backup->getKey() }})"
                                                wire:confirm="Restore the site files and database from this backup? Existing files are overwritten and the database is restored."
                                                wire:loading.attr="disabled"
                                                class="btn btn-secondary btn--small">Restore</button>
                                    @endif
                                    @if (! in_array($backup->status, ['requested', 'running'], true))
                                        <button type="button"
                                                wire:click="deleteBackup({{ $backup->getKey() }})"
                                                wire:confirm="Delete this site backup permanently?"
                                                class="btn btn-danger btn--small">Delete</button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="panel-table-empty">No site backups yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
