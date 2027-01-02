<?php

namespace App\Filament\Pages;

use App\Models\ApiToken;
use App\Services\Support\ActivityLogger;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Throwable;
use UnitEnum;

class ApiTokens extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'API tokens';

    protected static ?string $title = 'API tokens';

    protected static ?string $slug = 'api-tokens';

    protected static ?int $navigationSort = 4;

    protected string $view = 'filament.pages.api-tokens';

    public string $newName = '';

    /**
     * @var list<string>
     */
    public array $newScopes = ['status.read', 'domains.read'];

    public ?int $expiresInDays = null;

    /**
     * @var array{name: string, token: string}|null
     */
    public ?array $issuedToken = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    /**
     * @return Collection<int, ApiToken>
     */
    public function tokens()
    {
        return ApiToken::query()->latest('id')->get();
    }

    public function createToken(): void
    {
        $validated = $this->validate([
            'newName' => ['required', 'string', 'max:120'],
            'newScopes' => ['required', 'array', 'min:1'],
            'newScopes.*' => ['string', 'in:'.implode(',', array_keys(ApiToken::SCOPES))],
            'expiresInDays' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ]);

        try {
            [$token, $plain] = ApiToken::issue(
                $validated['newName'],
                $validated['newScopes'],
                auth()->user(),
                $validated['expiresInDays'] ?? null,
            );

            $this->issuedToken = ['name' => $token->name, 'token' => $plain];
            $this->newName = '';
            $this->expiresInDays = null;

            app(ActivityLogger::class)->log('api_token.create', "Created API token {$token->name}", [
                'token_id' => $token->getKey(),
                'scopes' => $token->scopes,
            ]);

            Notification::make()->title('API token created')->body('Copy the token now; it is shown once.')->success()->send();
        } catch (Throwable $exception) {
            Notification::make()->title('Could not create the API token')->body($exception->getMessage())->danger()->send();
        }
    }

    public function revokeToken(int $id): void
    {
        $token = ApiToken::query()->findOrFail($id);
        $name = $token->name;
        $token->delete();

        app(ActivityLogger::class)->log('api_token.revoke', "Revoked API token {$name}", ['token_id' => $id]);

        Notification::make()->title("API token {$name} revoked")->success()->send();
    }

    public function dismissToken(): void
    {
        $this->issuedToken = null;
    }
}
