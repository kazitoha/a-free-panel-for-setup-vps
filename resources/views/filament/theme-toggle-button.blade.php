<button
    type="button"
    x-data="{
        isDark: document.documentElement.classList.contains('dark'),
        get label() {
            return this.isDark ? 'Switch to light mode' : 'Switch to dark mode'
        },
        toggle() {
            const theme = this.isDark ? 'light' : 'dark'
            this.isDark = ! this.isDark
            window.dispatchEvent(new CustomEvent('theme-changed', { detail: theme }))
        },
    }"
    x-on:theme-changed.window="
        isDark =
            $event.detail === 'dark' ||
            ($event.detail === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches)
    "
    x-on:livewire:navigated.window="isDark = document.documentElement.classList.contains('dark')"
    x-bind:aria-label="label"
    x-bind:title="label"
    x-on:click="toggle()"
    class="panel-theme-toggle {{ $class ?? '' }}"
>
    <x-filament::icon icon="heroicon-o-moon" x-show="! isDark" x-cloak />
    <x-filament::icon icon="heroicon-o-sun" x-show="isDark" x-cloak />
</button>
