<x-filament-panels::page>
    <div class="space-y-6">
        <x-filament::section>
            <x-slot name="heading">Install a new PHP version</x-slot>
            <x-slot name="description">
                Install a new PHP series (for example <strong>8.6</strong>) without SSH. This installs common packages
                (cli, fpm, mysql, curl, mbstring, xml, zip, gd, intl, bcmath, opcache, sqlite3, readline) and enables
                <code>php8.x-fpm</code>. Existing sites keep their current PHP config until you switch them.
            </x-slot>

            <form wire:submit="queueInstall" class="flex flex-col gap-3 sm:flex-row sm:items-end">
                <div class="flex-1">
                    <label class="fi-fo-field-wrp-label inline-flex items-center gap-x-3 text-sm font-medium leading-6 text-gray-950 dark:text-white" for="installVersion">
                        PHP version
                    </label>
                    <div class="mt-2">
                        <input
                            id="installVersion"
                            type="text"
                            wire:model.live="installVersion"
                            placeholder="8.6"
                            autocomplete="off"
                            class="fi-input block w-full rounded-lg border-none bg-white px-3 py-2 text-sm text-gray-950 shadow-sm ring-1 ring-gray-950/10 transition duration-75 placeholder:text-gray-400 focus:ring-2 focus:ring-primary-600 dark:bg-white/5 dark:text-white dark:ring-white/20 dark:placeholder:text-gray-500"
                        />
                    </div>
                    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">
                        Format: <code>8.x</code> (example: 8.5, 8.6).
                        @if ($this->installableSeries() !== [])
                            Available from apt:
                            @foreach ($this->installableSeries() as $series)
                                <button
                                    type="button"
                                    wire:key="install-series-{{ $series }}"
                                    wire:click="useVersion(@js($series))"
                                    class="ms-1 rounded-md bg-primary-50 px-2 py-0.5 text-xs font-medium text-primary-700 hover:bg-primary-100 dark:bg-primary-500/10 dark:text-primary-400"
                                >PHP {{ $series }}</button>
                            @endforeach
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

        <div wire:poll.15s>
            {{ $this->content }}
        </div>
    </div>
</x-filament-panels::page>
