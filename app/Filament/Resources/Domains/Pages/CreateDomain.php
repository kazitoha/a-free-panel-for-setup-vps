<?php

namespace App\Filament\Resources\Domains\Pages;

use App\Filament\Resources\Domains\DomainResource;
use Filament\Resources\Pages\CreateRecord;

class CreateDomain extends CreateRecord
{
    protected static string $resource = DomainResource::class;

    /**
     * @var array{document_root?: bool, dns?: bool, database?: bool}
     */
    private array $provisionOptions = [];

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->provisionOptions = [
            'document_root' => (bool) ($data['provision_document_root'] ?? false),
            'dns' => (bool) ($data['provision_dns'] ?? false),
            'database' => (bool) ($data['provision_database'] ?? false),
        ];

        unset($data['provision_document_root'], $data['provision_dns'], $data['provision_database']);

        return DomainResource::normalizeData($data);
    }

    protected function afterCreate(): void
    {
        DomainResource::queueSync();
        DomainResource::provision($this->record, $this->provisionOptions);
    }
}
