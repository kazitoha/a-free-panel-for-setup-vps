@props(['tabs', 'active'])

@php
    $normalized = [];

    foreach ($tabs as $key => $tab) {
        $normalized[$key] = is_array($tab)
            ? [
                'label' => (string) ($tab['label'] ?? $key),
                'description' => (string) ($tab['description'] ?? ''),
                'icon' => (string) ($tab['icon'] ?? 'heroicon-o-squares-2x2'),
            ]
            : [
                'label' => (string) $tab,
                'description' => '',
                'icon' => 'heroicon-o-squares-2x2',
            ];
    }

    $activeTab = $normalized[$active] ?? null;
@endphp

<div class="panel-tab-layout">
    <nav class="panel-tabs" role="tablist" aria-orientation="vertical">
        @foreach ($normalized as $key => $tab)
            <button type="button"
                    role="tab"
                    aria-selected="{{ $active === $key ? 'true' : 'false' }}"
                    @class(['panel-tab', 'panel-tab--active' => $active === $key])
                    wire:click="setTab('{{ $key }}')">
                <span class="panel-tab-icon" aria-hidden="true">
                    <x-filament::icon :icon="$tab['icon']" />
                </span>
                <span class="panel-tab-text">
                    <span class="panel-tab-label">{{ $tab['label'] }}</span>
                    @if ($tab['description'] !== '')
                        <span class="panel-tab-description">{{ $tab['description'] }}</span>
                    @endif
                </span>
            </button>
        @endforeach
    </nav>

    <div class="panel-tab-content">
        @if ($activeTab !== null)
            <header class="panel-tab-content-header">
                <h2 class="panel-tab-content-title">{{ $activeTab['label'] }}</h2>
                @if ($activeTab['description'] !== '')
                    <p class="panel-tab-content-description">{{ $activeTab['description'] }}</p>
                @endif
            </header>
        @endif

        <div class="panel-tab-panel">
            {{ $slot }}
        </div>
    </div>
</div>
