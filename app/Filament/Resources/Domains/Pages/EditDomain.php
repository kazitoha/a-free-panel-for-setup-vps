<?php

namespace App\Filament\Resources\Domains\Pages;

use App\Filament\Resources\Domains\DomainResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditDomain extends EditRecord
{
    protected static string $resource = DomainResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return DomainResource::normalizeData($data);
    }

    protected function afterSave(): void
    {
        DomainResource::queueSync();
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->after(fn () => DomainResource::queueSync()),
        ];
    }
}
