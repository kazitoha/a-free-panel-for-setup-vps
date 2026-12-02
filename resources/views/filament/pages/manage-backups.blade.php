<x-filament-panels::page>
    <div class="space-y-4">
        <section class="space-y-4 rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div>
                <h2 class="text-sm font-semibold text-gray-950 dark:text-white">Google Drive</h2>
                <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                    Database-only backups are uploaded to your Google Drive.
                </p>
            </div>

            @if (! $googleConfigured)
                <div class="rounded-lg border border-warning-500/30 bg-warning-500/10 p-4 text-sm text-warning-700 dark:text-warning-400">
                    Add <code>GOOGLE_DRIVE_CLIENT_ID</code> and <code>GOOGLE_DRIVE_CLIENT_SECRET</code> to the server environment,
                    then register <code>{{ route('google-drive.callback') }}</code> as an authorized redirect URI in Google Cloud.
                </div>
            @elseif (! $googleConnected)
                <a href="{{ route('google-drive.connect') }}"
                   class="inline-flex items-center rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white hover:bg-primary-500">
                    Connect with Google
                </a>
            @else
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p class="text-sm text-success-600 dark:text-success-400">
                        Connected{{ $googleEmail ? ' as '.$googleEmail : '' }}
                    </p>
                    <a href="{{ route('google-drive.connect') }}"
                       class="rounded-lg border border-gray-950/10 px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-white/10 dark:text-gray-200 dark:hover:bg-white/5">
                        Change Google account
                    </a>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-4 border-t border-gray-950/5 pt-4 dark:border-white/10">
                    <div>
                        <p class="text-sm font-medium text-gray-950 dark:text-white">Automatic daily backup</p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">
                            Runs every day at 2:00 AM in the server timezone.
                        </p>
                    </div>
                    <div class="flex items-center gap-3">
                        <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                            <input type="checkbox" wire:model="dailyBackupsEnabled" class="rounded border-gray-300 text-primary-600 shadow-sm focus:ring-primary-500">
                            Enable
                        </label>
                        <button type="button"
                                wire:click="saveSchedule"
                                wire:loading.attr="disabled"
                                class="rounded-lg border border-gray-950/10 px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50 dark:border-white/10 dark:text-gray-200 dark:hover:bg-white/5">
                            Save schedule
                        </button>
                    </div>
                </div>

                <button type="button"
                        wire:click="requestBackup"
                        wire:loading.attr="disabled"
                        class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white hover:bg-primary-500 disabled:opacity-50">
                    Back up now
                </button>
            @endif

            @if (session('error'))
                <p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ session('error') }}</p>
            @endif

            @if (session('success'))
                <p role="status" class="text-sm text-success-600 dark:text-success-400">{{ session('success') }}</p>
            @endif
        </section>

        <section class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="border-b border-gray-950/5 px-4 py-3 dark:border-white/10">
                <h2 class="text-sm font-semibold text-gray-950 dark:text-white">Backup history</h2>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="px-4 py-2 font-medium">Requested by</th>
                            <th class="px-4 py-2 font-medium">Status</th>
                            <th class="px-4 py-2 font-medium">File</th>
                            <th class="px-4 py-2 font-medium">When</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-950/5 dark:divide-white/10">
                        @forelse ($this->recentBackups() as $backup)
                            <tr>
                                <td class="px-4 py-2.5 text-gray-600 dark:text-gray-300">{{ $backup->requested_by }}</td>
                                <td class="px-4 py-2.5">
                                    @php $colors = ['requested' => 'text-gray-500', 'running' => 'text-warning-500', 'success' => 'text-success-500', 'failed' => 'text-danger-500']; @endphp
                                    <span class="{{ $colors[$backup->status] ?? 'text-gray-500' }}">{{ $backup->status }}</span>
                                    @if ($backup->message)
                                        <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $backup->message }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-2.5 text-gray-600 dark:text-gray-300">{{ $backup->file_name ?? '—' }}</td>
                                <td class="px-4 py-2.5 text-gray-600 dark:text-gray-300">{{ $backup->created_at?->diffForHumans() }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="px-4 py-6 text-center text-gray-500 dark:text-gray-400">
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
