@props(['tabs', 'active'])

<div class="panel-tabs" role="tablist">
    @foreach ($tabs as $key => $label)
        <button type="button"
                role="tab"
                aria-selected="{{ $active === $key ? 'true' : 'false' }}"
                @class(['panel-tab', 'panel-tab--active' => $active === $key])
                wire:click="setTab('{{ $key }}')">
            {{ $label }}
        </button>
    @endforeach
</div>
