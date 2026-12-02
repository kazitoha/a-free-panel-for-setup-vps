<x-filament-panels::page>
    <div wire:poll.30s="refreshSnapshot">
        {{ $this->content }}
    </div>
</x-filament-panels::page>
