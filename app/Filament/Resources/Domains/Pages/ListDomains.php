<?php

namespace App\Filament\Resources\Domains\Pages;

use App\Filament\Resources\Domains\DomainResource;
use App\Services\Dns\PowerDnsClient;
use App\Services\Domains\DomainSyncer;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Throwable;

class ListDomains extends ListRecords
{
    protected static string $resource = DomainResource::class;

    public function getSubheading(): ?string
    {
        return 'Manage websites, DNS records, PHP runtime and deployments from one place.';
    }

    public function mount(): void
    {
        parent::mount();

        $this->syncPowerDns(notify: false);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('syncPowerDns')
                ->label('Sync PowerDNS zones')
                ->icon('heroicon-m-arrow-path')
                ->color('gray')
                ->outlined()
                ->visible(fn (): bool => app(PowerDnsClient::class)->configured())
                ->requiresConfirmation()
                ->modalDescription('Imports PowerDNS zones that are missing from the Domains list as inactive entries. Existing domains and the Caddy config are not touched.')
                ->action(fn () => $this->syncPowerDns(force: true)),

            CreateAction::make()
                ->label('Add domain')
                ->icon('heroicon-m-plus'),
        ];
    }

    public function syncPowerDns(bool $notify = true, bool $force = false): void
    {
        try {
            $result = app(DomainSyncer::class)->syncFromPowerDns($force);
        } catch (Throwable $exception) {
            if ($notify) {
                Notification::make()
                    ->title('Could not sync PowerDNS zones')
                    ->body($exception->getMessage())
                    ->danger()
                    ->send();
            }

            return;
        }

        if (! $notify) {
            return;
        }

        Notification::make()
            ->title('PowerDNS zones synced')
            ->body(sprintf(
                '%d new domain(s) imported as inactive, %d existing domain(s) linked to their zone.',
                $result['imported'],
                $result['linked'],
            ))
            ->success()
            ->send();
    }
}
