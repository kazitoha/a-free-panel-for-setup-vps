<x-filament-panels::page>
    <div class="space-y-4" wire:poll.30s>
        <p class="text-sm text-gray-500 dark:text-gray-400">
            Security and minor updates for the packages this panel manages (Caddy, PHP 8.4).
            Upgrades run through a restricted, allowlisted agent from the server scheduler — never a raw root shell.
            Major PHP version changes are not handled here; Caddy points at a fixed <code>php8.4-fpm.sock</code>.
        </p>

        @if (! $this->agentAvailable())
            <div class="rounded-lg border border-danger-500/30 bg-danger-500/10 p-4 text-sm text-danger-600 dark:text-danger-400">
                The <code>panel-upgrade</code> agent is not installed on this server yet.
                See <code>deploy/</code> in the repo for the installation steps.
            </div>
        @endif

        <div class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="flex items-center justify-between border-b border-gray-950/5 px-4 py-3 dark:border-white/10">
                <h2 class="text-sm font-semibold text-gray-950 dark:text-white">
                    Upgradable packages
                    @if ($this->lastCheckedAt())
                        <span class="ml-1 font-normal text-gray-500 dark:text-gray-400">· checked {{ $this->lastCheckedAt() }}</span>
                    @endif
                </h2>
            </div>
            <table class="w-full text-sm">
                <thead class="text-left text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                    <tr>
                        <th class="px-4 py-2 font-medium">Package</th>
                        <th class="px-4 py-2 font-medium">Version</th>
                        <th class="px-4 py-2 font-medium">Repository</th>
                        <th class="px-4 py-2 font-medium"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-950/5 dark:divide-white/10">
                    @forelse ($this->upgradablePackages() as $package)
                        <tr>
                            <td class="px-4 py-2.5 font-medium text-gray-950 dark:text-white">{{ $package['name'] }}</td>
                            <td class="px-4 py-2.5 text-gray-600 dark:text-gray-300">{{ $package['current'] }} → {{ $package['new'] }}</td>
                            <td class="px-4 py-2.5 text-gray-600 dark:text-gray-300">{{ $package['source'] }}</td>
                            <td class="px-4 py-2.5 text-right">
                                <button type="button"
                                        wire:click="requestUpgrade('{{ $package['name'] }}')"
                                        wire:confirm="Upgrade {{ $package['name'] }}? The related service may restart."
                                        wire:loading.attr="disabled"
                                        {{ $this->agentAvailable() ? '' : 'disabled' }}
                                        class="rounded-lg bg-primary-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-primary-500 disabled:opacity-50">
                                    Update
                                </button>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="px-4 py-6 text-center text-gray-500 dark:text-gray-400">
                                Nothing to upgrade.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="border-b border-gray-950/5 px-4 py-3 dark:border-white/10">
                <h2 class="text-sm font-semibold text-gray-950 dark:text-white">Upgrade history</h2>
            </div>
            <table class="w-full text-sm">
                <thead class="text-left text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                    <tr>
                        <th class="px-4 py-2 font-medium">Package</th>
                        <th class="px-4 py-2 font-medium">Requested by</th>
                        <th class="px-4 py-2 font-medium">Status</th>
                        <th class="px-4 py-2 font-medium">When</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-950/5 dark:divide-white/10">
                    @forelse ($this->recentUpdates() as $update)
                        <tr>
                            <td class="px-4 py-2.5 font-medium text-gray-950 dark:text-white">{{ $update->package }}</td>
                            <td class="px-4 py-2.5 text-gray-600 dark:text-gray-300">{{ $update->requested_by }}</td>
                            <td class="px-4 py-2.5">
                                @php $colors = ['requested' => 'text-gray-500', 'running' => 'text-warning-500', 'success' => 'text-success-500', 'failed' => 'text-danger-500']; @endphp
                                <span class="{{ $colors[$update->status] ?? 'text-gray-500' }}">{{ $update->status }}</span>
                            </td>
                            <td class="px-4 py-2.5 text-gray-600 dark:text-gray-300">{{ $update->created_at?->diffForHumans() }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="px-4 py-6 text-center text-gray-500 dark:text-gray-400">
                                No upgrades yet.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</x-filament-panels::page>
