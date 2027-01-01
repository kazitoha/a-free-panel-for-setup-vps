<x-filament-widgets::widget>
    @php($report = $this->report())

    <x-filament::section
        heading="Security health score"
        description="Weighted checks across accounts, updates, backups, certificates, firewall and host hardening"
    >
        <div class="sec-health">
            <div class="sec-health-summary sec-health-summary--{{ $report['status'] }}">
                <div class="sec-health-ring" style="--sec-score: {{ max(0, min(100, $report['score'])) }}">
                    <div class="sec-health-ring-inner">
                        <span class="sec-health-score">{{ $report['score'] }}</span>
                        <span class="sec-health-grade">Grade {{ $report['grade'] }}</span>
                    </div>
                </div>
                <div class="sec-health-copy">
                    <p class="sec-health-title">{{ $report['summary'] }}</p>
                    <p class="sec-health-sub">{{ count(array_filter($report['checks'], fn ($check) => $check['status'] === 'pass')) }}/{{ count($report['checks']) }} checks passing · refreshes with the scheduler audit (every 10 minutes)</p>
                </div>
            </div>

            <div class="sec-health-grid">
                @foreach ($report['checks'] as $check)
                    <div class="sec-health-check sec-health-check--{{ $check['status'] }}">
                        <div class="sec-health-check-head">
                            <span class="sec-health-dot" aria-hidden="true"></span>
                            <span class="sec-health-check-label">{{ $check['label'] }}</span>
                            <span class="sec-health-check-status">{{ ucfirst($check['status']) }}</span>
                        </div>
                        <p class="sec-health-check-detail">{{ $check['detail'] }}</p>
                        @if ($check['action'] && $check['action']['url'])
                            <a href="{{ $check['action']['url'] }}" class="sec-health-action" wire:navigate>
                                {{ $check['action']['label'] }} →
                            </a>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
