<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MailuAutoConnectTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/panel-mailu-connect-'.bin2hex(random_bytes(5));
        mkdir($this->base, 0755, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);

        parent::tearDown();
    }

    public function test_it_enables_the_mailu_api_generates_a_token_and_writes_panel_env(): void
    {
        $mailuEnv = $this->base.'/mailu.env';
        $dotEnv = $this->base.'/.env';
        $panelEnv = $this->base.'/panel.env';

        file_put_contents($mailuEnv, "DOMAIN=example.com\nHOSTNAMES=mail.example.com\nAPI=false\nAPI_TOKEN=\nSECRET_KEY=keepme\n");
        file_put_contents($dotEnv, "DOMAIN=example.com\nAPI=false\nAPI_TOKEN=\n");
        file_put_contents($panelEnv, "APP_NAME=Panel\n");

        Http::fake([
            'https://mail.example.com/api/v1/domain' => Http::response([['name' => 'example.com']], 200),
        ]);

        $this->artisan('panel:mailu-connect', [
            '--env-file' => $mailuEnv,
            '--panel-env' => $panelEnv,
            '--skip-restart' => true,
        ])->assertSuccessful();

        $mailuContents = file_get_contents($mailuEnv);
        $this->assertStringContainsString("API=true\n", $mailuContents);
        $this->assertStringContainsString("SECRET_KEY=keepme\n", $mailuContents);
        $this->assertMatchesRegularExpression('/^API_TOKEN=([a-f0-9]{48})$/m', $mailuContents);
        preg_match('/^API_TOKEN=([a-f0-9]{48})$/m', $mailuContents, $matches);
        $token = $matches[1];

        $dotContents = file_get_contents($dotEnv);
        $this->assertStringContainsString('API=true', $dotContents);
        $this->assertStringContainsString('API_TOKEN='.$token, $dotContents);

        $panelContents = file_get_contents($panelEnv);
        $this->assertStringContainsString('MAILU_API_URL=https://mail.example.com/api', $panelContents);
        $this->assertStringContainsString('MAILU_API_TOKEN='.$token, $panelContents);
        $this->assertStringContainsString('MAILU_WEB_URL=https://mail.example.com', $panelContents);
        $this->assertStringContainsString('APP_NAME=Panel', $panelContents);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://mail.example.com/api/v1/domain'
            && $request->hasHeader('Authorization', 'Bearer '.$token));
    }

    public function test_existing_api_token_is_reused_and_updated_in_the_panel_env(): void
    {
        $mailuEnv = $this->base.'/mailu.env';
        $panelEnv = $this->base.'/panel.env';

        file_put_contents($mailuEnv, "HOSTNAME=mail.custom.test\nDOMAIN=example.com\nAPI=true\nAPI_TOKEN=existing-token\n");
        file_put_contents($panelEnv, "MAILU_API_URL=https://old.example/api\nMAILU_API_TOKEN=old\n");

        Http::fake(['*' => Http::response([], 200)]);

        $this->artisan('panel:mailu-connect', [
            '--env-file' => $mailuEnv,
            '--panel-env' => $panelEnv,
            '--skip-restart' => true,
        ])->assertSuccessful();

        $panelContents = file_get_contents($panelEnv);
        $this->assertStringContainsString('MAILU_API_URL=https://mail.custom.test/api', $panelContents);
        $this->assertStringContainsString('MAILU_API_TOKEN=existing-token', $panelContents);
        $this->assertStringContainsString('MAILU_WEB_URL=https://mail.custom.test', $panelContents);
        $this->assertStringNotContainsString('old.example', $panelContents);
    }

    public function test_it_falls_back_to_the_local_mailu_api_when_the_public_host_does_not_resolve(): void
    {
        $mailuEnv = $this->base.'/mailu.env';
        $panelEnv = $this->base.'/panel.env';

        file_put_contents($mailuEnv, "DOMAIN=example.com\nHOSTNAMES=mail.example.com\nAPI=true\nAPI_TOKEN=local-token\n");
        file_put_contents($panelEnv, "APP_NAME=Panel\n");

        Http::fake([
            'https://mail.example.com/api/v1/domain' => Http::response([], 500),
            'http://127.0.0.1:8090/api/v1/domain' => Http::response([['name' => 'example.com']], 200),
        ]);

        $this->artisan('panel:mailu-connect', [
            '--env-file' => $mailuEnv,
            '--panel-env' => $panelEnv,
            '--skip-restart' => true,
        ])->assertSuccessful();

        $panelContents = file_get_contents($panelEnv);
        $this->assertStringContainsString('MAILU_API_URL=http://127.0.0.1:8090/api', $panelContents);
        $this->assertStringContainsString('MAILU_WEB_URL=https://mail.example.com', $panelContents);
        $this->assertStringContainsString('MAILU_API_TOKEN=local-token', $panelContents);
    }

    public function test_missing_mailu_is_a_noop(): void
    {
        $this->artisan('panel:mailu-connect', [
            '--env-file' => $this->base.'/missing.env',
            '--panel-env' => $this->base.'/panel.env',
            '--skip-restart' => true,
        ])->expectsOutputToContain('No Mailu installation found')->assertSuccessful();

        $this->assertFileDoesNotExist($this->base.'/panel.env');
    }
}
