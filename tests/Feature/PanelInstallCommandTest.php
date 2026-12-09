<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PanelInstallCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_an_admin_from_options(): void
    {
        $this->artisan('panel:install', [
            '--email' => 'owner@example.com',
            '--password' => 'super-secret-pw',
            '--name' => 'Owner',
            '--skip-migrate' => true,
        ])->assertExitCode(0);

        $admin = User::query()->where('email', 'owner@example.com')->first();

        $this->assertNotNull($admin);
        $this->assertSame('Owner', $admin->name);
        $this->assertTrue(Hash::check('super-secret-pw', $admin->password));
    }

    public function test_it_requires_a_valid_admin_email(): void
    {
        $this->artisan('panel:install', ['--skip-migrate' => true])
            ->assertExitCode(1);

        $this->assertSame(0, User::query()->count());
    }

    public function test_it_keeps_the_existing_password_without_force(): void
    {
        $admin = User::factory()->create([
            'email' => 'owner@example.com',
            'password' => 'original-password',
        ]);

        $this->artisan('panel:install', [
            '--email' => 'owner@example.com',
            '--password' => 'different-password',
            '--skip-migrate' => true,
        ])->assertExitCode(0);

        $this->assertTrue(Hash::check('original-password', $admin->fresh()->password));
    }

    public function test_it_resets_the_password_with_force(): void
    {
        $admin = User::factory()->create([
            'email' => 'owner@example.com',
            'password' => 'original-password',
        ]);

        $this->artisan('panel:install', [
            '--email' => 'owner@example.com',
            '--password' => 'different-password',
            '--force' => true,
            '--skip-migrate' => true,
        ])->assertExitCode(0);

        $this->assertTrue(Hash::check('different-password', $admin->fresh()->password));
    }

    public function test_it_rejects_a_short_password(): void
    {
        $this->artisan('panel:install', [
            '--email' => 'owner@example.com',
            '--password' => 'short',
            '--skip-migrate' => true,
        ])->assertExitCode(1);

        $this->assertSame(0, User::query()->count());
    }
}
