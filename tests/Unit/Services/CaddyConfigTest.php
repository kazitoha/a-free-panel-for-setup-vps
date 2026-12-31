<?php

namespace Tests\Unit\Services;

use App\Models\CaddyConfigChange;
use App\Services\Hosting\CaddyAgent;
use App\Services\Hosting\CaddyConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

class CaddyConfigTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    private string $drafts;

    protected function setUp(): void
    {
        parent::setUp();

        $base = sys_get_temp_dir().'/panel-caddy-'.bin2hex(random_bytes(6));
        $this->directory = $base.'/caddy';
        $this->drafts = $base.'/drafts';

        mkdir($this->directory.'/conf.d', 0755, true);
        mkdir($this->drafts, 0755, true);

        file_put_contents($this->directory.'/Caddyfile', "{\n\tadmin off\n}\n\nimport conf.d/*.caddy\n");
        file_put_contents($this->directory.'/conf.d/site.caddy', "example.com {\n\trespond \"hi\"\n}\n");
        file_put_contents($this->directory.'/notes.txt', 'not caddy');

        config([
            'panel.caddy_config_path' => $this->directory,
            'panel.caddy_drafts_path' => $this->drafts,
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname($this->directory));

        parent::tearDown();
    }

    public function test_it_lists_only_caddy_configuration_files(): void
    {
        $files = collect((new CaddyConfig)->files())->pluck('name');

        $this->assertTrue($files->contains('Caddyfile'));
        $this->assertTrue($files->contains('conf.d/site.caddy'));
        $this->assertFalse($files->contains('notes.txt'));
    }

    public function test_it_reads_files_and_rejects_everything_outside_the_directory(): void
    {
        $config = new CaddyConfig;

        $this->assertStringContainsString('import conf.d', $config->read($this->directory.'/Caddyfile'));

        $this->expectException(RuntimeException::class);

        $config->read(__FILE__);
    }

    public function test_it_queues_a_draft_change(): void
    {
        $config = new CaddyConfig;

        $change = $config->request(
            $this->directory.'/Caddyfile',
            "{\n\tadmin off\n}\n",
            'admin@example.com',
        );

        $this->assertSame('requested', $change->status);
        $this->assertFileExists($change->draft_path);
        $this->assertSame(1, CaddyConfigChange::query()->count());
    }

    public function test_it_refuses_duplicate_pending_changes_and_empty_content(): void
    {
        $config = new CaddyConfig;
        $config->request($this->directory.'/Caddyfile', '{ }', 'admin@example.com');

        try {
            $config->request($this->directory.'/Caddyfile', '{ }', 'admin@example.com');
            $this->fail('A duplicate pending change was queued.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('already waiting', $exception->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $config->request($this->directory.'/conf.d/site.caddy', '   ', 'admin@example.com');
    }

    public function test_cancelling_a_pending_change_removes_its_draft(): void
    {
        $config = new CaddyConfig;
        $change = $config->request($this->directory.'/Caddyfile', '{ }', 'admin@example.com');

        $config->cancel($change);

        $this->assertSame('cancelled', $change->fresh()->status);
        $this->assertFileDoesNotExist($change->draft_path);
    }

    public function test_it_applies_pending_changes_through_the_agent(): void
    {
        $config = new CaddyConfig;
        $change = $config->request($this->directory.'/Caddyfile', '{ }', 'admin@example.com');

        $agent = new class extends CaddyAgent
        {
            /** @var list<array{string, string}> */
            public array $calls = [];

            public function available(): bool
            {
                return true;
            }

            public function apply(string $draftPath, string $targetPath): array
            {
                $this->calls[] = [$draftPath, $targetPath];

                return ['ok' => true];
            }
        };

        $result = $config->applyPending($agent);

        $this->assertSame(['applied' => 1, 'failed' => 0], $result);
        $this->assertSame('applied', $change->fresh()->status);
        $this->assertFileDoesNotExist($change->draft_path);
        $this->assertCount(1, $agent->calls);
        $this->assertSame($this->directory.'/Caddyfile', $agent->calls[0][1]);
    }

    public function test_failed_applies_are_recorded_with_the_error(): void
    {
        $config = new CaddyConfig;
        $change = $config->request($this->directory.'/Caddyfile', '{ }', 'admin@example.com');

        $agent = new class extends CaddyAgent
        {
            public function available(): bool
            {
                return true;
            }

            public function apply(string $draftPath, string $targetPath): array
            {
                throw new RuntimeException('Caddy validation failed');
            }
        };

        $result = $config->applyPending($agent);

        $this->assertSame(['applied' => 0, 'failed' => 1], $result);
        $this->assertSame('failed', $change->fresh()->status);
        $this->assertStringContainsString('validation failed', (string) $change->fresh()->message);
    }
}
