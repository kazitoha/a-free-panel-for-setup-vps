<?php

namespace App\Filament\Resources\Domains\Pages;

use App\Filament\Resources\Domains\DomainResource;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditDomain extends EditRecord
{
    protected static string $resource = DomainResource::class;

    /**
     * @var array{document_root?: bool, dns?: bool, database?: bool}
     */
    private array $provisionOptions = [];

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['cloudflare_api_token'] = '';

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->provisionOptions = [
            'document_root' => (bool) ($data['provision_document_root'] ?? false),
            'dns' => (bool) ($data['provision_dns'] ?? false),
            'database' => (bool) ($data['provision_database'] ?? false),
        ];

        unset($data['provision_document_root'], $data['provision_dns'], $data['provision_database']);

        $user = auth()->user();

        if ($user instanceof User && $user->isClient()) {
            unset($data['client_id']);
        }

        return DomainResource::normalizeData($data);
    }

    protected function afterSave(): void
    {
        DomainResource::queueSync();
        DomainResource::provision($this->record, $this->provisionOptions);
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->after(fn () => DomainResource::queueSync()),
        ];
    }
}
