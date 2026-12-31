<?php

namespace Tests\Feature;

use App\Services\Hosting\CaddyAgent;
use App\Services\Hosting\PhpMyAdminCaddy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Mockery\MockInterface;
use Tests\TestCase;

class PhpMyAdminCaddyTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private string $directory;

    private string $drafts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/panel-pma-caddy-'.bin2hex(random_bytes(6));
        $this->directory = $this->base.'/caddy';
        $this->drafts = $this->base.'/drafts';
        mkdir($this->directory.'/sites.d', 0755, true);

        config([
            'panel.caddy_config_path' => $this->directory,
            'panel.caddy_drafts_path' => $this->drafts,
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);

        parent::tearDown();
    }

    public function test_it_only_removes_basic_auth_from_phpmyadmin_blocks(): void
    {
        $contents = <<<'CADDY'
        panel.example.com {
            handle_path /phpmyadmin/* {
                basic_auth {
                    dbadmin $2a$14$hash
                }
                root * /var/www/phpmyadmin
            }
        }

        :8080 {
            basic_auth {
                dbadmin $2a$14$hash
            }
            root * /var/www/phpmyadmin
        }

        other.example.com {
            basic_auth {
                user $2a$14$other
            }
            respond "private"
        }
        CADDY;

        $result = app(PhpMyAdminCaddy::class)->stripBasicAuth('Caddyfile', $contents);

        $this->assertIsString($result);
        $this->assertStringNotContainsString('$2a$14$hash', $result);
        $this->assertStringNotContainsString("handle_path /phpmyadmin/* {\n            basic_auth", $result);
        $this->assertStringContainsString('other.example.com {', $result);
        $this->assertStringContainsString('basic_auth {', $result);
        $this->assertStringContainsString('user $2a$14$other', $result);
        $this->assertStringContainsString('root * /var/www/phpmyadmin', $result);
    }

    public function test_it_removes_basic_auth_from_a_whole_phpmyadmin_site_file(): void
    {
        $contents = <<<'CADDY'
        :8081 {
            basic_auth {
                dbadmin $2a$14$hash
            }
            root * /var/www/phpmyadmin
            php_fastcgi unix//run/php/php8.4-fpm.sock
            file_server
        }
        CADDY;

        $result = app(PhpMyAdminCaddy::class)->stripBasicAuth('phpmyadmin.caddy', $contents);

        $this->assertIsString($result);
        $this->assertStringNotContainsString('basic_auth', $result);
        $this->assertStringNotContainsString('$2a$14$hash', $result);
        $this->assertStringContainsString('root * /var/www/phpmyadmin', $result);
    }

    public function test_it_returns_null_when_nothing_needs_changing(): void
    {
        $contents = "panel.example.com {\n    respond \"ok\"\n}\n";

        $this->assertNull(app(PhpMyAdminCaddy::class)->stripBasicAuth('Caddyfile', $contents));
    }

    public function test_command_applies_the_normalized_caddy_file_through_the_agent(): void
    {
        file_put_contents($this->directory.'/Caddyfile', <<<'CADDY'
        panel.example.com {
            handle_path /phpmyadmin/* {
                basic_auth {
                    dbadmin $2a$14$hash
                }
                root * /var/www/phpmyadmin
            }
        }
        CADDY);

        $applied = [];

        $this->mock(CaddyAgent::class, function (MockInterface $mock) use (&$applied): void {
            $mock->shouldReceive('available')->zeroOrMoreTimes()->andReturn(true);
            $mock->shouldReceive('apply')->once()->andReturnUsing(function (string $draft, string $target) use (&$applied): array {
                $applied[] = [
                    'draft' => $draft,
                    'target' => $target,
                    'contents' => (string) file_get_contents($draft),
                ];

                return ['ok' => true];
            });
        });

        $this->artisan('phpmyadmin:configure-caddy')
            ->expectsOutputToContain('Removed basic auth from')
            ->assertExitCode(0);

        $this->assertCount(1, $applied);
        $this->assertSame(realpath($this->directory.'/Caddyfile'), $applied[0]['target']);
        $this->assertStringNotContainsString('basic_auth', $applied[0]['contents']);
        $this->assertStringContainsString('root * /var/www/phpmyadmin', $applied[0]['contents']);
        $this->assertFileDoesNotExist($applied[0]['draft']);
    }
}
