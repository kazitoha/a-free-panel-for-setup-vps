<x-filament-panels::page>
    <div class="panel-stack" wire:poll.30s="refreshSnapshot">
        <div class="panel-page-intro">
            <div class="panel-page-intro-text">
                <h2 class="panel-title">Firewall &amp; ports</h2>
                <p class="panel-subtle">Review UFW rules, queue allow/deny changes and inspect listening services.</p>
            </div>
        </div>

        <x-panel-tabs :tabs="['firewall' => 'UFW firewall', 'listening' => 'Listening services', 'history' => 'Recent changes']" :active="$tab" />

        {{ $this->content }}
    </div>
</x-filament-panels::page>
