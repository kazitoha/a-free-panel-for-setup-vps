<?php

namespace App\Filament\Pages;

use App\Models\Client;
use App\Services\Support\ActivityLogger;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Throwable;
use UnitEnum;

class ManageClients extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'Clients';

    protected static ?string $title = 'Clients';

    protected static ?string $slug = 'clients';

    protected static ?int $navigationSort = 5;

    protected string $view = 'filament.pages.clients';

    /**
     * @var array{name: string, email: string, limit_domains: ?int, limit_databases: ?int, limit_mailboxes: ?int, disk_quota_mb: ?int, is_active: bool, notes: string}
     */
    public array $form = [
        'name' => '',
        'email' => '',
        'limit_domains' => null,
        'limit_databases' => null,
        'limit_mailboxes' => null,
        'disk_quota_mb' => null,
        'is_active' => true,
        'notes' => '',
    ];

    public ?int $editingId = null;

    public ?string $error = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    /**
     * @return Collection<int, Client>
     */
    public function clients()
    {
        return Client::query()->withCount('domains')->orderBy('name')->get();
    }

    public function edit(int $id): void
    {
        $client = Client::query()->findOrFail($id);

        $this->editingId = $client->getKey();
        $this->form = [
            'name' => $client->name,
            'email' => (string) $client->email,
            'limit_domains' => $client->limit_domains,
            'limit_databases' => $client->limit_databases,
            'limit_mailboxes' => $client->limit_mailboxes,
            'disk_quota_mb' => $client->disk_quota_mb,
            'is_active' => $client->is_active,
            'notes' => (string) $client->notes,
        ];
    }

    public function cancel(): void
    {
        $this->editingId = null;
        $this->resetForm();
    }

    public function save(): void
    {
        $this->error = null;
        $validated = $this->validate([
            'form.name' => ['required', 'string', 'max:120'],
            'form.email' => ['nullable', 'email', 'max:190'],
            'form.limit_domains' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'form.limit_databases' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'form.limit_mailboxes' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'form.disk_quota_mb' => ['nullable', 'integer', 'min:1', 'max:1048576'],
            'form.is_active' => ['required', 'boolean'],
            'form.notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $data = [
                'name' => $validated['form']['name'],
                'email' => filled($validated['form']['email'] ?? null) ? $validated['form']['email'] : null,
                'limit_domains' => $validated['form']['limit_domains'] ?? null,
                'limit_databases' => $validated['form']['limit_databases'] ?? null,
                'limit_mailboxes' => $validated['form']['limit_mailboxes'] ?? null,
                'disk_quota_mb' => $validated['form']['disk_quota_mb'] ?? null,
                'is_active' => (bool) $validated['form']['is_active'],
                'notes' => filled($validated['form']['notes'] ?? null) ? $validated['form']['notes'] : null,
            ];

            if ($this->editingId !== null) {
                $client = Client::query()->findOrFail($this->editingId);
                $client->update($data);
                $event = 'client.update';
                $message = "Updated client {$client->name}";
            } else {
                $client = Client::query()->create($data);
                $event = 'client.create';
                $message = "Created client {$client->name}";
            }

            app(ActivityLogger::class)->log($event, $message, ['client_id' => $client->getKey()]);

            Notification::make()->title($message)->success()->send();
            $this->cancel();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('Could not save the client')->body($exception->getMessage())->danger()->send();
        }
    }

    public function delete(int $id): void
    {
        $client = Client::query()->findOrFail($id);

        if ($client->domains()->exists()) {
            Notification::make()->title('Move or delete this client\'s domains first')->warning()->send();

            return;
        }

        $name = $client->name;
        $client->delete();

        app(ActivityLogger::class)->log('client.delete', "Deleted client {$name}", ['client_id' => $id]);
        Notification::make()->title("Deleted client {$name}")->success()->send();
    }

    private function resetForm(): void
    {
        $this->form = [
            'name' => '',
            'email' => '',
            'limit_domains' => null,
            'limit_databases' => null,
            'limit_mailboxes' => null,
            'disk_quota_mb' => null,
            'is_active' => true,
            'notes' => '',
        ];
        $this->resetValidation();
    }
}
