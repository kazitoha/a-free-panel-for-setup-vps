<x-filament-panels::page>
    @php
        $tones = [
            'danger' => 'fm-level--danger',
            'warning' => 'fm-level--warning',
            'info' => 'fm-level--info',
            'gray' => 'fm-level--gray',
        ];
    @endphp

    <div class="panel-stack" @if ($autoRefresh) wire:poll.10s="reload" @endif>
        @if ($files === [])
            <div class="panel-notice panel-notice--warning" role="status">
                <h2 class="panel-notice-title">No log files found</h2>
                <p>
                    Looking in <code>{{ implode(', ', config('panel.log_viewer_paths', []) ?: [storage_path('logs')]) }}</code>.
                    Set <code>LOG_VIEWER_PATHS</code> on the server to add more directories.
                </p>
            </div>
        @else
            <div class="panel-page-intro">
                <div class="panel-page-intro-text">
                    <h2 class="panel-title">Log viewer</h2>
                    <p class="panel-subtle">
                        {{ $this->fileSize }} · {{ count($entries) }} {{ \Illuminate\Support\Str::plural('entry', count($entries)) }} shown
                    </p>
                </div>

                <div class="panel-actions">
                    <button type="button" wire:click="reload" class="btn btn-secondary">
                        Refresh
                    </button>
                    <button type="button"
                            wire:click="downloadFile"
                            class="btn btn-secondary">
                        Download
                    </button>
                    @if (auth()->user()?->isAdmin())
                    <button type="button"
                            wire:click="clearFile"
                            wire:confirm="Truncate {{ basename($file) }}? This cannot be undone."
                            class="btn btn-danger">
                        Clear log
                    </button>
                    @endif
                </div>
            </div>

            <section class="panel-card panel-card--padded panel-stack--tight">
                <div>
                    <h3 class="panel-title">File &amp; filters</h3>
                    <p class="panel-subtle">Pick a log file, filter by level and search within the latest entries.</p>
                </div>

                <div class="fm-log-controls">
                    <div class="fm-grow">
                        <label class="panel-label" for="log-file">File</label>
                        <x-filament::input.wrapper>
                            <x-filament::input.select id="log-file" wire:model.live="file">
                                @foreach ($files as $logFile)
                                    <option value="{{ $logFile['path'] }}">
                                        {{ $logFile['name'] }} · {{ \App\Services\Files\FileManager::humanSize($logFile['size']) }}
                                    </option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                    </div>

                    <div>
                        <label class="panel-label" for="log-level">Level</label>
                        <x-filament::input.wrapper>
                            <x-filament::input.select id="log-level" wire:model.live="level">
                                @foreach (\App\Services\Files\LogViewer::LEVELS as $logLevel)
                                    <option value="{{ $logLevel }}">{{ ucfirst($logLevel) }}</option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                    </div>

                    <div>
                        <label class="panel-label" for="log-lines">Entries</label>
                        <x-filament::input.wrapper>
                            <x-filament::input.select id="log-lines" wire:model.live="lines">
                                @foreach ([100, 300, 500, 1000, 2000] as $option)
                                    <option value="{{ $option }}">{{ $option }}</option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                    </div>

                    <div class="fm-log-search">
                        <label class="panel-label" for="log-search">Search</label>
                        <x-filament::input.wrapper>
                            <x-filament::input
                                id="log-search"
                                type="search"
                                wire:model.live.debounce.400ms="search"
                                placeholder="message text"
                                autocomplete="off"
                            />
                        </x-filament::input.wrapper>
                    </div>
                </div>

                <label class="panel-checkbox">
                    <input type="checkbox" wire:model.live="autoRefresh">
                    Auto refresh every 10 seconds
                </label>
            </section>

            <section class="panel-card panel-card--clip">
                @if ($entries === [])
                    <p class="fm-log-empty">
                        No entries match the current filters.
                    </p>
                @else
                    <div class="fm-log-list">
                        @foreach ($entries as $index => $entry)
                            <article class="fm-log-entry" wire:key="log-{{ $index }}-{{ md5($entry['message']) }}">
                                <header class="fm-log-entry-head">
                                    <span class="fm-level {{ $tones[$this->levelTone($entry['level'])] ?? 'fm-level--gray' }}">
                                        {{ strtoupper($entry['level']) }}
                                    </span>
                                    <span class="panel-dim">{{ $entry['timestamp'] }}</span>
                                </header>
                                <pre class="fm-log-message">{{ $entry['message'] }}</pre>
                            </article>
                        @endforeach
                    </div>
                @endif
            </section>
        @endif
    </div>
</x-filament-panels::page>
