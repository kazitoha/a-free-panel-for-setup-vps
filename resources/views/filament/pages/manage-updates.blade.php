<x-filament-panels::page>
    <div wire:poll.30s>
        {{ $this->content }}
    </div>
</x-filament-panels::page>
