<x-filament-panels::page>
    <div class="panel-stack" wire:poll.15s>
        @php
            $versionOptions = $this->phpVersionOptions();
            $hasInstallableSeries = collect($versionOptions)->contains(
                fn (array $option): bool => ! $option['installed'],
            );
        @endphp

        <div class="panel-page-intro">
            <div class="panel-page-intro-text">
                <h2 class="panel-title">PHP versions</h2>
                <p class="panel-subtle">Manage installed PHP series and queue new PHP installs or updates.</p>
            </div>
        </div>

        <x-panel-tabs :tabs="[
            'installed' => ['label' => 'Installed', 'description' => 'Installed PHP series and FPM status', 'icon' => 'heroicon-o-code-bracket'],
            'install' => ['label' => 'Install new', 'description' => 'Install or update PHP series', 'icon' => 'heroicon-o-plus-circle'],
            'jobs' => ['label' => 'Recent jobs', 'description' => 'PHP install and update jobs', 'icon' => 'heroicon-o-clock'],
        ]" :active="$tab">

        @if ($tab === 'install')
        <section class="panel-card panel-card--padded panel-stack--tight">
            <div>
                <h2 class="panel-title">Install a new PHP version</h2>
                <p class="panel-subtle">
                    Install a new PHP series without SSH. This installs common packages
                    (cli, fpm, mysql, curl, mbstring, xml, zip, gd, intl, bcmath, opcache, sqlite3, readline) and enables
                    <code>php8.x-fpm</code>. Existing sites keep their current PHP config until you switch them.
                </p>
            </div>

            <form wire:submit="queueInstall" class="panel-inline-fields">
                <label class="panel-field panel-field--host" for="installVersion">
                    <span class="panel-label">PHP version</span>
                    <select
                        id="installVersion"
                        wire:model.live="installVersion"
                        class="panel-input"
                        @disabled($versionOptions === [])
                    >
                        <option value="">
                            {{ $versionOptions === [] ? 'No PHP versions available yet' : 'Select a PHP version' }}
                        </option>
                        @foreach ($versionOptions as $option)
                            <option value="{{ $option['version'] }}"{{ $option['installed'] ? ' disabled' : '' }}>{{ $option['label'] }}</option>
                        @endforeach
                    </select>
                </label>

                <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">
                    Install
                </button>
            </form>

            <p class="panel-subtle">
                Versions available from the configured apt repositories appear here automatically. Installed versions are disabled.
                @if (! $hasInstallableSeries)
                    No new PHP versions are installable right now; the list refreshes with the package index.
                @endif
            </p>
        </section>
        @else
        <div>{{ $this->content }}</div>
        @endif
        </x-panel-tabs>
    </div>
</x-filament-panels::page>
