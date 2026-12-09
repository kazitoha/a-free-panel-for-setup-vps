<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class InstallPanel extends Command
{
    protected $signature = 'panel:install
        {--email= : Admin email address (defaults to PANEL_ADMIN_EMAIL)}
        {--password= : Admin password (defaults to PANEL_ADMIN_PASSWORD or a random one)}
        {--name= : Admin display name}
        {--force : Reset the password when the admin already exists}
        {--skip-migrate : Do not run migrations first}';

    protected $description = 'Prepare a fresh panel database and create the first admin user';

    public function handle(): int
    {
        $this->ensureSqliteDatabaseExists();

        if (! $this->option('skip-migrate')) {
            $this->components->info('Running migrations');
            $this->call('migrate', ['--force' => true]);
        }

        $email = $this->resolveEmail();

        if ($email === null) {
            $this->components->error('An admin email is required. Pass --email=you@example.com or set PANEL_ADMIN_EMAIL.');

            return self::FAILURE;
        }

        $password = (string) ($this->option('password') ?: env('PANEL_ADMIN_PASSWORD') ?: Str::password(24));

        if (strlen($password) < 8) {
            $this->components->error('The admin password must be at least 8 characters long.');

            return self::FAILURE;
        }

        $name = (string) ($this->option('name') ?: 'Panel Admin');
        $admin = User::query()->where('email', $email)->first();

        if ($admin !== null && ! $this->option('force')) {
            $this->components->warn("An admin with {$email} already exists; its password was left unchanged.");
            $this->components->info('Use --force to reset the password.');
            $this->components->bulletList(["Admin: {$email}", 'URL: '.url('/admin')]);

            return self::SUCCESS;
        }

        if ($admin === null) {
            $admin = User::query()->create([
                'name' => $name,
                'email' => $email,
                'password' => $password,
            ]);

            $this->components->info("Created admin {$email}");
        } else {
            $admin->update(['name' => $name, 'password' => $password]);
            $this->components->info("Reset password for {$email}");
        }

        $this->newLine();
        $this->components->twoColumnDetail('<fg=green;options=bold>Panel URL</>', url('/admin'));
        $this->components->twoColumnDetail('<fg=green;options=bold>Admin email</>', $admin->email);

        if (Hash::check($password, $admin->fresh()->password)) {
            $this->components->twoColumnDetail('<fg=green;options=bold>Admin password</>', $password);
        }

        $this->components->warn('Store the password now; it is not saved anywhere else.');

        return self::SUCCESS;
    }

    private function resolveEmail(): ?string
    {
        $email = trim((string) ($this->option('email') ?: env('PANEL_ADMIN_EMAIL')));

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }

    private function ensureSqliteDatabaseExists(): void
    {
        if (config('database.default') !== 'sqlite') {
            return;
        }

        $path = (string) config('database.connections.sqlite.database');

        if ($path === '' || $path === ':memory:') {
            return;
        }

        $absolute = str_starts_with($path, '/') ? $path : base_path($path);

        if (! file_exists($absolute)) {
            touch($absolute);
            $this->components->info("Created SQLite database at {$absolute}");
        }
    }
}
