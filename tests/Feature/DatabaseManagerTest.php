<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Databases\DatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class DatabaseManagerTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_is_unavailable_without_admin_credentials(): void
    {
        config([
            'database.connections.mysql_admin.username' => null,
            'database.connections.mysql_admin.password' => null,
        ]);

        $manager = app(DatabaseManager::class);

        $this->assertFalse($manager->available());
        $this->assertSame([], $manager->databases());
        $this->assertSame([], $manager->users());

        $this->expectException(RuntimeException::class);
        $manager->createDatabase('valid_name');
    }

    public function test_identifiers_are_validated(): void
    {
        $manager = app(DatabaseManager::class);

        $this->assertSame('my_db', $manager->validateIdentifier(' my_db ', 64, 'database'));
        $this->assertSame('user_1', $manager->validateUsername('user_1'));

        $this->expectException(RuntimeException::class);
        $manager->validateIdentifier('bad-name; drop database x', 64, 'database');
    }

    public function test_system_databases_and_users_are_protected(): void
    {
        config([
            'database.connections.mysql.database' => 'vps_panel',
            'database.connections.mysql.username' => 'panel_user',
        ]);

        $manager = app(DatabaseManager::class);

        foreach (['mysql', 'information_schema', 'performance_schema', 'sys', 'pdns', 'vps_panel'] as $database) {
            $this->assertTrue($manager->isProtectedDatabase($database), $database);
        }

        $this->assertFalse($manager->isProtectedDatabase('site_db'));

        foreach (['root', 'debian-sys-maint', 'panel_dba', 'panel_ro', 'pdns_user', 'panel_user'] as $user) {
            $this->assertTrue($manager->isProtectedUser($user), $user);
        }

        $this->assertFalse($manager->isProtectedUser('site_user'));
    }

    public function test_dropping_a_protected_database_is_refused_before_touching_mysql(): void
    {
        config(['database.connections.mysql_admin.username' => 'panel_dba']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('protected');

        app(DatabaseManager::class)->dropDatabase('pdns');
    }

    public function test_short_passwords_and_protected_users_are_refused(): void
    {
        config(['database.connections.mysql_admin.username' => 'panel_dba']);

        try {
            app(DatabaseManager::class)->createUser('site_user', 'short');
            $this->fail('Expected a short password to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('at least 8', $exception->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('reserved');
        app(DatabaseManager::class)->createUser('root', 'long-enough-password');
    }

    public function test_grant_privileges_rejects_unknown_privileges(): void
    {
        config(['database.connections.mysql_admin.username' => 'panel_dba']);

        $this->expectException(RuntimeException::class);
        app(DatabaseManager::class)->grantPrivileges('site_user', 'site_db', ['SUPER']);
    }

    public function test_databases_page_renders_for_admin_and_is_admin_only(): void
    {
        config(['database.connections.mysql_admin.username' => null]);

        $admin = User::factory()->create();
        $operator = User::factory()->create(['role' => User::ROLE_OPERATOR]);

        $this->actingAs($admin)
            ->get('/admin/databases')
            ->assertOk()
            ->assertSee('MySQL admin access is not configured')
            ->assertSee('Open phpMyAdmin')
            ->assertSee(route('admin.phpmyadmin.signon'), false);

        $this->actingAs($operator)
            ->get('/admin/databases')
            ->assertForbidden();
    }

    public function test_auxiliary_mysql_connections_do_not_use_the_panel_sqlite_database_path(): void
    {
        $keys = ['DB_DATABASE', 'DB_ADMIN_DATABASE', 'DB_READONLY_DATABASE'];
        $original = [];

        foreach ($keys as $key) {
            $original[$key] = [
                'env' => $_ENV[$key] ?? null,
                'server' => $_SERVER[$key] ?? null,
                'putenv' => getenv($key),
            ];
        }

        try {
            $sqlitePath = '/var/www/panel/database/database.sqlite';

            $_ENV['DB_DATABASE'] = $sqlitePath;
            $_SERVER['DB_DATABASE'] = $sqlitePath;
            putenv('DB_DATABASE='.$sqlitePath);

            foreach (['DB_ADMIN_DATABASE', 'DB_READONLY_DATABASE'] as $key) {
                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);
            }

            $config = require config_path('database.php');

            $this->assertSame('mysql', $config['connections']['mysql_admin']['database']);
            $this->assertSame('mysql', $config['connections']['mysql_readonly']['database']);
        } finally {
            foreach ($original as $key => $value) {
                if ($value['env'] === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $value['env'];
                }

                if ($value['server'] === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $value['server'];
                }

                if ($value['putenv'] === false) {
                    putenv($key);
                } else {
                    putenv($key.'='.$value['putenv']);
                }
            }
        }
    }
}
