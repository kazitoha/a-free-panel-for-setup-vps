<x-filament-widgets::widget>
    @php($items = $this->items())

    <x-filament::section
        heading="Needs attention"
        :description="$items === [] ? null : count($items).' '.(\Illuminate\Support\Str::plural('item', count($items))).' worth a look'"
    >
        @if ($items === [])
            <div class="attention-empty">
                <span class="panel-badge panel-badge--ok">All clear</span>
                <span>No failed checks, pending updates or expiring certificates.</span>
            </div>
        @else
            <div class="attention-list">
                @foreach ($items as $item)
                    <a href="{{ $item['url'] }}" class="attention-row" wire:navigate>
                        <span @class(['attention-icon', 'attention-icon--'.$item['level']])>
                            <x-filament::icon :icon="$item['icon']" class="size-4" />
                        </span>

                        <span class="attention-text">
                            <span class="attention-title">{{ $item['title'] }}</span>
                            <span class="attention-sub">{{ $item['description'] }}</span>
                        </span>

                        <span class="attention-go">
                            {{ $item['action'] }}
                            <x-filament::icon icon="heroicon-m-arrow-right" class="attention-go-icon" />
                        </span>
                    </a>
                @endforeach
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
