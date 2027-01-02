<?php

namespace App\Filament\Resources\Domains\Pages;

use App\Filament\Resources\Domains\DomainResource;
use App\Models\Client;
use App\Models\User;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

class CreateDomain extends CreateRecord
{
    protected static string $resource = DomainResource::class;

    /**
     * @var array{document_root?: bool, dns?: bool, database?: bool}
     */
    private array $provisionOptions = [];

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $user = auth()->user();

        if ($user instanceof User && $user->isClient()) {
            $client = $user->client;

            if ($client === null || ! $client->is_active) {
                throw ValidationException::withMessages(['data.domain' => 'Your client account is not active.']);
            }

            if (! $client->canAddDomain()) {
                throw ValidationException::withMessages(['data.domain' => 'Your client account has reached its domain limit.']);
            }

            $data['client_id'] = $client->getKey();
        } elseif (! empty($data['client_id'])) {
            $client = Client::query()->find($data['client_id']);

            if ($client !== null && ! $client->canAddDomain()) {
                throw ValidationException::withMessages(['data.domain' => "The client {$client->name} has reached its domain limit."]);
            }
        }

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
