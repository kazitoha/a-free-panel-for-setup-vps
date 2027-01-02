<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Databases\PostgresManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class PostgresSupportTest extends TestCase
{
    use RefreshDatabase;

    public function test_postgres_manager_reports_unavailable_without_configuration(): void
    {
        config([
            'database.connections.pgsql_admin.username' => null,
            'database.connections.pgsql_admin.password' => null,
        ]);

        $manager = app(PostgresManager::class);

        $this->assertFalse($manager->available());
        $this->assertFalse($manager->connected());
        $this->assertSame([], $manager->databases());
        $this->assertSame([], $manager->users());
    }

    public function test_postgres_manager_validates_identifiers_and_passwords(): void
    {
        $manager = app(PostgresManager::class);

        $this->assertSame('my_db', $manager->validateIdentifier('my_db', 63, 'database'));

        try {
            $manager->validateIdentifier('drop table; --', 63, 'database');
            $this->fail('Expected invalid identifier rejection.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Invalid PostgreSQL', $exception->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $manager->validatePassword('short');
    }

    public function test_admin_postgres_page_renders_the_configuration_notice(): void
    {
        config(['database.connections.pgsql_admin.username' => null]);
        $this->actingAs(User::factory()->create());

        $this->get('/admin/postgres')
            ->assertOk()
            ->assertSee('PostgreSQL admin access is not configured');
    }
}
