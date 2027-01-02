<?php

namespace App\Filament\Pages;

use App\Models\Domain;
use App\Models\SftpUser;
use App\Services\Files\SftpUserManager;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Throwable;
use UnitEnum;

class SftpUsers extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFolderArrowDown;

    protected static string|UnitEnum|null $navigationGroup = 'Sites';

    protected static ?string $navigationLabel = 'SFTP users';

    protected static ?string $title = 'SFTP users';

    protected static ?string $slug = 'sftp-users';

    protected static ?int $navigationSort = 5;

    protected string $view = 'filament.pages.sftp-users';

    public string $username = '';

    public string $password = '';

    public ?int $domainId = null;

    /**
     * @var array{username: string, password: string}|null
     */
    public ?array $credentials = null;

    public ?string $error = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    /**
     * @return Collection<int, SftpUser>
     */
    public function users()
    {
        return SftpUser::query()->with('domain')->latest('id')->get();
    }

    /**
     * @return Collection<int, Domain>
     */
    public function domains()
    {
        return Domain::query()->orderBy('domain')->get();
    }

    public function available(): bool
    {
        return app(SftpUserManager::class)->available();
    }

    public function createUser(SftpUserManager $manager): void
    {
        $this->error = null;
        $validated = $this->validate([
            'username' => ['required', 'string', 'max:31', 'regex:/^[a-zA-Z][a-zA-Z0-9_-]{2,30}$/'],
            'password' => ['nullable', 'string', 'min:8', 'max:200'],
            'domainId' => ['nullable', 'integer', 'exists:domains,id'],
        ]);

        $password = trim((string) ($validated['password'] ?? ''));

        if ($password === '') {
            $password = Str::password(18, symbols: false);
        }

        try {
            $user = $manager->create($validated['username'], $password, $validated['domainId'] ?: null, (string) (auth()->user()?->email ?? 'panel'));

            $this->credentials = ['username' => $user->username, 'password' => $password];
            $this->username = '';
            $this->password = '';
            $this->domainId = null;

            Notification::make()->title("SFTP user {$user->username} created")->body('The password is shown once in the notice above the table.')->success()->send();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('Could not create the SFTP user')->body($exception->getMessage())->danger()->send();
        }
    }

    public function resetPassword(int $userId, SftpUserManager $manager): void
    {
        $user = SftpUser::query()->findOrFail($userId);
        $password = Str::password(18, symbols: false);

        try {
            $manager->changePassword($user, $password, (string) (auth()->user()?->email ?? 'panel'));
            $this->credentials = ['username' => $user->username, 'password' => $password];
            Notification::make()->title("Password reset for {$user->username}")->success()->send();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('Could not reset the password')->body($exception->getMessage())->danger()->send();
        }
    }

    public function toggleUser(int $userId, SftpUserManager $manager): void
    {
        $user = SftpUser::query()->findOrFail($userId);

        try {
            $manager->setEnabled($user, ! $user->is_enabled, (string) (auth()->user()?->email ?? 'panel'));
            Notification::make()->title($user->is_enabled ? "Enabled {$user->username}" : "Disabled {$user->username}")->success()->send();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('Could not update the SFTP user')->body($exception->getMessage())->danger()->send();
        }
    }

    public function deleteUser(int $userId, SftpUserManager $manager): void
    {
        $user = SftpUser::query()->findOrFail($userId);

        try {
            $manager->delete($user, (string) (auth()->user()?->email ?? 'panel'));
            Notification::make()->title("Deleted SFTP user {$user->username}")->success()->send();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('Could not delete the SFTP user')->body($exception->getMessage())->danger()->send();
        }
    }

    public function dismissCredentials(): void
    {
        $this->credentials = null;
    }
}
