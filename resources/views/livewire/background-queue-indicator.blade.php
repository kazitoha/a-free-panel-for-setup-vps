<div wire:poll.10s class="fi-topbar-item">
    <x-filament::dropdown placement="bottom-end" teleport width="w-80">
        <x-slot name="trigger">
            <button
                type="button"
                title="Background jobs"
                aria-label="Background jobs"
                class="relative flex h-9 w-9 items-center justify-center rounded-lg text-gray-500 transition hover:bg-gray-950/5 hover:text-gray-700 dark:text-gray-400 dark:hover:bg-white/5 dark:hover:text-gray-200"
            >
                <x-filament::icon
                    icon="heroicon-o-arrow-path"
                    class="h-5 w-5 {{ $queue['counts']['running'] > 0 ? 'animate-spin text-primary-500' : '' }}"
                />

                @if ($queue['counts']['running'] + $queue['counts']['queued'] > 0)
                    <span
                        class="absolute -end-1 -top-1 grid min-w-4 place-items-center rounded-full bg-primary-600 px-1 text-[10px] font-semibold leading-4 text-white"
                    >
                        {{ $queue['counts']['running'] + $queue['counts']['queued'] }}
                    </span>
                @elseif ($queue['counts']['failed'] > 0)
                    <span class="absolute -end-1 -top-1 grid h-2 w-2 place-items-center rounded-full bg-danger-600"></span>
                @endif
            </button>
        </x-slot>

        <div class="max-h-[26rem] overflow-y-auto">
            <div class="flex items-center justify-between gap-3 border-b border-gray-200 px-4 py-3 dark:border-white/10">
                <div>
                    <p class="text-sm font-semibold text-gray-950 dark:text-white">Background jobs</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">
                        @if ($queue['counts']['running'] > 0)
                            {{ $queue['counts']['running'] }} running · {{ $queue['counts']['queued'] }} queued
                        @elseif ($queue['counts']['queued'] > 0)
                            {{ $queue['counts']['queued'] }} queued, waiting for the scheduler
                        @elseif (! $queue['empty'])
                            Nothing running — {{ count($queue['recent']) }} finished recently
                        @else
                            Nothing queued or running
                        @endif
                    </p>
                </div>

                @if (! $queue['empty'])
                    <span class="shrink-0 text-sm font-semibold tabular-nums text-primary-600 dark:text-primary-400">
                        {{ $queue['percent'] }}%
                    </span>
                @endif
            </div>

            @if ($queue['running'] !== [])
                <div class="border-b border-gray-200 px-4 py-3 dark:border-white/10">
                    <p class="mb-2 text-[11px] font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Running</p>

                    <ul class="space-y-3">
                        @foreach ($queue['running'] as $job)
                            <li wire:key="running-{{ $job['key'] }}">
                                <div class="flex items-baseline justify-between gap-2">
                                    <p class="truncate text-sm font-medium text-gray-950 dark:text-white">{{ $job['label'] }}</p>
                                    <p class="shrink-0 text-xs tabular-nums text-gray-500 dark:text-gray-400">
                                        @if ($job['percent'] !== null)
                                            {{ $job['percent'] }}% · {{ $job['elapsed'] }}
                                        @else
                                            {{ $job['elapsed'] }}
                                        @endif
                                    </p>
                                </div>

                                <div class="mt-1 h-1.5 w-full overflow-hidden rounded-full bg-gray-200 dark:bg-white/10">
                                    @if ($job['percent'] !== null)
                                        <div
                                            class="h-full rounded-full bg-primary-500 transition-all duration-700"
                                            style="width: {{ $job['percent'] }}%"
                                        ></div>
                                    @else
                                        <div class="h-full w-1/3 animate-pulse rounded-full bg-primary-500"></div>
                                    @endif
                                </div>

                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                    {{ $job['requestedBy'] }}
                                    @if ($job['estimate'])
                                        · usually ~{{ $job['estimate'] >= 60 ? intdiv($job['estimate'], 60).'m' : $job['estimate'].'s' }}
                                    @endif
                                </p>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($queue['queued'] !== [])
                <div class="border-b border-gray-200 px-4 py-3 dark:border-white/10">
                    <p class="mb-2 text-[11px] font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Queued</p>

                    <ul class="space-y-2">
                        @foreach ($queue['queued'] as $job)
                            <li wire:key="queued-{{ $job['key'] }}" class="flex items-center gap-2">
                                <span class="grid h-5 w-5 shrink-0 place-items-center rounded-full bg-gray-100 text-[10px] font-semibold text-gray-600 dark:bg-white/10 dark:text-gray-300">
                                    {{ $job['position'] }}
                                </span>
                                <p class="min-w-0 flex-1 truncate text-sm text-gray-700 dark:text-gray-200">{{ $job['label'] }}</p>
                                <span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ $job['waiting'] }}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($queue['recent'] !== [])
                <div class="px-4 py-3">
                    <p class="mb-2 text-[11px] font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                        Finished · last {{ $queue['recentMinutes'] }} min
                    </p>

                    <ul class="space-y-2">
                        @foreach ($queue['recent'] as $job)
                            <li wire:key="recent-{{ $job['key'] }}" class="flex items-start gap-2">
                                <x-filament::icon
                                    :icon="$job['status'] === 'success' ? 'heroicon-o-check-circle' : 'heroicon-o-x-circle'"
                                    class="mt-0.5 h-4 w-4 shrink-0 {{ $job['status'] === 'success' ? 'text-success-600 dark:text-success-400' : 'text-danger-600 dark:text-danger-400' }}"
                                />
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-sm text-gray-700 dark:text-gray-200">{{ $job['label'] }}</p>
                                    <p class="text-xs text-gray-500 dark:text-gray-400">
                                        {{ $job['status'] }} · took {{ $job['duration'] }} · {{ $job['ago'] }} ago
                                    </p>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($queue['empty'])
                <div class="px-4 py-6 text-center">
                    <p class="text-sm text-gray-500 dark:text-gray-400">
                        Nothing is queued or running. Package updates, backups, firewall and Caddy changes appear here
                        while the scheduler works on them.
                    </p>
                </div>
            @endif

            <div class="border-t border-gray-200 px-4 py-2 dark:border-white/10">
                <a
                    href="{{ \App\Filament\Pages\ManageUpdates::getUrl() }}"
                    class="text-xs font-medium text-primary-600 hover:underline dark:text-primary-400"
                >
                    Open package updates
                </a>
            </div>
        </div>
    </x-filament::dropdown>
</div>
