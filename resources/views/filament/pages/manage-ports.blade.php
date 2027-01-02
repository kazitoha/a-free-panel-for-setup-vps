<x-filament-panels::page>
    <div class="panel-stack" wire:poll.30s="refreshSnapshot">
        <div class="panel-page-intro">
            <div class="panel-page-intro-text">
                <h2 class="panel-title">Firewall &amp; ports</h2>
                <p class="panel-subtle">Review UFW rules, queue allow/deny changes and inspect listening services.</p>
            </div>
        </div>

        <x-panel-tabs :tabs="[
            'firewall' => ['label' => 'UFW firewall', 'description' => 'Firewall rules and allow/deny actions', 'icon' => 'heroicon-o-shield-check'],
            'listening' => ['label' => 'Listening services', 'description' => 'TCP and UDP ports currently listening', 'icon' => 'heroicon-o-signal'],
            'history' => ['label' => 'Recent changes', 'description' => 'Queued firewall changes', 'icon' => 'heroicon-o-clock'],
        ]" :active="$tab">
            {{ $this->content }}
        </x-panel-tabs>
    </div>
</x-filament-panels::page>
