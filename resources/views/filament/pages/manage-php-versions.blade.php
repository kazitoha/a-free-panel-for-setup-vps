<x-filament-panels::page>
    <div class="space-y-6" wire:poll.15s>
        @php
            $versionOptions = $this->phpVersionOptions();
            $hasInstallableSeries = collect($versionOptions)->contains(
                fn (array $option): bool => ! $option['installed'],
            );
        @endphp

        <x-filament::section>
            <x-slot name="heading">Install a new PHP version</x-slot>
            <x-slot name="description">
                Install a new PHP series without SSH. This installs common packages
                (cli, fpm, mysql, curl, mbstring, xml, zip, gd, intl, bcmath, opcache, sqlite3, readline) and enables
                <code>php8.x-fpm</code>. Existing sites keep their current PHP config until you switch them.
            </x-slot>

            <form wire:submit="queueInstall" class="flex flex-col gap-3 sm:flex-row sm:items-end">
                <div class="flex-1">
                    <label class="fi-fo-field-wrp-label inline-flex items-center gap-x-3 text-sm font-medium leading-6 text-gray-950 dark:text-white" for="installVersion">
                        PHP version
                    </label>
                    <div class="mt-2">
                        <select
                            id="installVersion"
                            wire:model.live="installVersion"
                            class="fi-input block w-full rounded-lg border-none bg-white px-3 py-2 text-sm text-gray-950 shadow-sm ring-1 ring-gray-950/10 transition duration-75 focus:ring-2 focus:ring-primary-600 dark:bg-white/5 dark:text-white dark:ring-white/20"
                            @disabled($versionOptions === [])
                        >
                            <option value="">
                                {{ $versionOptions === [] ? 'No PHP versions available yet' : 'Select a PHP version' }}
                            </option>
                            @foreach ($versionOptions as $option)
                                <option value="{{ $option['version'] }}"{{ $option['installed'] ? ' disabled' : '' }}>{{ $option['label'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">
                        Versions available from the configured apt repositories appear here automatically. Installed versions are disabled.
                        @if (! $hasInstallableSeries)
                            No new PHP versions are installable right now; the list refreshes with the package index.
                        @endif
                    </p>
                </div>

                <div>
                    <x-filament::button type="submit" icon="heroicon-o-plus">
                        Install
                    </x-filament::button>
                </div>
            </form>
        </x-filament::section>

        <div>
            {{ $this->content }}
        </div>
    </div>
</x-filament-panels::page>
