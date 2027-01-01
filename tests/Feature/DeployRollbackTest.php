<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\DomainDeploy;
use App\Models\Incident;
use App\Services\Domains\DomainDeployer;
use App\Services\Support\ActivityLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class DeployRollbackTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/panel-deploy-'.bin2hex(random_bytes(5));
        $this->root = $this->base.'/site';
        mkdir($this->root, 0755, true);

        config([
            'panel.domain_roots' => [$this->base],
            'panel.deploy_health_attempts' => 1,
            'panel.deploy_health_delay_seconds' => 0,
        ]);

        $this->git(['init', '-q']);
        $this->git(['config', 'user.email', 'deploy@example.test']);
        $this->git(['config', 'user.name', 'Deploy Bot']);
        file_put_contents($this->root.'/version.txt', 'v1');
        $this->git(['add', '.']);
        $this->git(['commit', '-q', '-m', 'first']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);

        parent::tearDown();
    }

    /**
     * @param  list<string>  $arguments
     */
    private function git(array $arguments, ?string $directory = null): string
    {
        $process = new Process(array_merge(['git'], $arguments), $directory ?? $this->root);
        $process->run();

        if (! $process->isSuccessful()) {
            $this->fail('git failed: '.$process->getErrorOutput());
        }

        return trim($process->getOutput());
    }

    private function gitHead(?string $directory = null): string
    {
        return $this->git(['rev-parse', 'HEAD'], $directory);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function domain(array $attributes = []): Domain
    {
        return Domain::factory()->create(array_merge([
            'domain' => 'deploy.example.com',
            'type' => Domain::TYPE_PROXY,
            'document_root' => null,
            'php_version' => null,
            'app_root' => $this->root,
            'deploy_command' => 'echo deployed',
        ], $attributes));
    }

    public function test_deploy_runs_pre_and_post_hooks_and_records_git_refs(): void
    {
        Http::fake(['https://deploy.example.com/up' => Http::response('ok', 200)]);

        $domain = $this->domain([
            'deploy_command' => 'echo deploy >> hooks.log && git -c user.email=a@b -c user.name=A commit --allow-empty -m deployed -q',
            'pre_deploy_command' => 'echo pre >> hooks.log',
            'post_deploy_command' => 'echo post >> hooks.log',
            'health_check_url' => 'https://deploy.example.com/up',
            'deploy_requested_at' => now(),
            'deploy_requested_by' => 'admin@example.test',
        ]);

        $before = $this->gitHead();

        $this->artisan('domains:deploy')->assertSuccessful();

        $deploy = DomainDeploy::query()->where('domain_id', $domain->getKey())->sole();
        $after = $this->gitHead();

        $this->assertSame('success', $deploy->status);
        $this->assertSame($before, $deploy->previous_ref);
        $this->assertSame($after, $deploy->release_ref);
        $this->assertNotSame($before, $after);
        $this->assertSame('passed', $deploy->health_status);
        $this->assertStringContainsString('HTTP 200', (string) $deploy->health_message);
        $this->assertSame("pre\ndeploy\npost", trim((string) file_get_contents($this->root.'/hooks.log')));
        $this->assertStringContainsString('[pre-deploy hook]', (string) $deploy->output);
        $this->assertStringContainsString('[post-deploy hook]', (string) $deploy->output);
    }

    public function test_pre_deploy_hook_failure_aborts_before_deploy_command(): void
    {
        $domain = $this->domain([
            'deploy_command' => 'touch should-not-run',
            'pre_deploy_command' => 'echo pre-boom; exit 7',
            'deploy_requested_at' => now(),
        ]);

        $this->artisan('domains:deploy')->assertSuccessful();

        $deploy = DomainDeploy::query()->where('domain_id', $domain->getKey())->sole();

        $this->assertSame('failed', $deploy->status);
        $this->assertSame(7, $deploy->exit_code);
        $this->assertStringContainsString('Pre-deploy hook failed', (string) $deploy->output);
        $this->assertFileDoesNotExist($this->root.'/should-not-run');
    }

    public function test_laravel_queue_is_restarted_after_a_successful_deploy(): void
    {
        file_put_contents($this->root.'/artisan', "<?php echo \"queue restarted\\n\";\n");

        $domain = $this->domain([
            'type' => Domain::TYPE_LARAVEL,
            'php_version' => '8.4',
            'document_root' => '/site/public',
            'app_root' => $this->root,
            'deploy_command' => 'echo ok',
            'deploy_requested_at' => now(),
        ]);

        $this->artisan('domains:deploy')->assertSuccessful();

        $deploy = DomainDeploy::query()->where('domain_id', $domain->getKey())->sole();

        $this->assertSame('success', $deploy->status);
        $this->assertStringContainsString('[queue restart]', (string) $deploy->output);
        $this->assertStringContainsString('queue restarted', (string) $deploy->output);
    }

    public function test_failed_health_check_automatically_rolls_back_and_raises_incident(): void
    {
        Http::fake(['https://deploy.example.com/up' => Http::response('down', 500)]);

        $before = $this->gitHead();
        $domain = $this->domain([
            'deploy_command' => 'echo v2 > version.txt && git add version.txt && git -c user.email=a@b -c user.name=A commit -q -m second',
            'health_check_url' => 'https://deploy.example.com/up',
            'deploy_requested_at' => now(),
        ]);

        $this->artisan('domains:deploy')->assertSuccessful();

        $deploy = DomainDeploy::query()->where('domain_id', $domain->getKey())->sole();

        $this->assertSame('rolled_back', $deploy->status);
        $this->assertSame('failed', $deploy->health_status);
        $this->assertStringContainsString('HTTP 500', (string) $deploy->health_message);
        $this->assertNotNull($deploy->rolled_back_at);
        $this->assertStringContainsString('auto-rollback (reverted)', (string) $deploy->output);
        $this->assertSame('v1', trim((string) file_get_contents($this->root.'/version.txt')));
        $this->assertSame($before, $this->gitHead());
        $this->assertSame('rolled_back', $domain->fresh()->deploy_status);

        $incident = Incident::query()->where('key', 'domain:deploy:'.$domain->getKey().':health')->sole();
        $this->assertTrue($incident->isOpen());
        $this->assertSame('critical', $incident->severity);
    }

    public function test_manual_rollback_from_deploy_history_restores_previous_commit(): void
    {
        $domain = $this->domain();

        $domain->update(['deploy_requested_at' => now(), 'deploy_requested_by' => 'admin@example.test']);
        $this->artisan('domains:deploy')->assertSuccessful();
        $domain->refresh();
        $first = DomainDeploy::query()->where('domain_id', $domain->getKey())->firstOrFail();
        $ref1 = $first->release_ref;

        $domain->update([
            'deploy_command' => 'echo v2 > version.txt && git add version.txt && git -c user.email=a@b -c user.name=A commit -q -m second',
            'deploy_requested_at' => now(),
        ]);
        $this->artisan('domains:deploy')->assertSuccessful();
        $domain->refresh();
        $second = DomainDeploy::query()->where('domain_id', $domain->getKey())->latest('id')->firstOrFail();
        $this->assertSame('v2', trim((string) file_get_contents($this->root.'/version.txt')));

        app(DomainDeployer::class)->requestRollback($domain, $second, 'admin@example.test', app(ActivityLogger::class));
        $this->artisan('domains:deploy')->assertSuccessful();

        $second->refresh();
        $rollback = DomainDeploy::query()->where('domain_id', $domain->getKey())->latest('id')->firstOrFail();

        $this->assertSame('rolled_back', $second->status);
        $this->assertNotNull($second->rolled_back_at);
        $this->assertSame('success', $rollback->status);
        $this->assertTrue($rollback->is_rollback);
        $this->assertSame($second->getKey(), $rollback->rollback_of_id);
        $this->assertSame($ref1, $rollback->release_ref);
        $this->assertSame($ref1, $this->gitHead());
        $this->assertSame('v1', trim((string) file_get_contents($this->root.'/version.txt')));
        $this->assertSame('rolled_back', $domain->fresh()->deploy_status);
    }

    public function test_rollback_command_overrides_git_reset(): void
    {
        $domain = $this->domain();

        $domain->update(['deploy_requested_at' => now()]);
        $this->artisan('domains:deploy')->assertSuccessful();
        $domain->refresh();
        $deploy = DomainDeploy::query()->where('domain_id', $domain->getKey())->sole();
        $head = $this->gitHead();

        $domain->update(['rollback_command' => 'echo custom-rollback > rollback.txt']);

        app(DomainDeployer::class)->requestRollback($domain, $deploy, 'admin@test', app(ActivityLogger::class));
        $this->artisan('domains:deploy')->assertSuccessful();

        $rollback = DomainDeploy::query()->where('domain_id', $domain->getKey())->latest('id')->firstOrFail();

        $this->assertSame('success', $rollback->status);
        $this->assertStringContainsString('custom-rollback', (string) file_get_contents($this->root.'/rollback.txt'));
        $this->assertSame($head, $this->gitHead());
    }

    public function test_symlink_release_strategy_clones_switches_and_rolls_back_symlink_on_health_failure(): void
    {
        $origin = $this->base.'/origin';
        mkdir($origin, 0755, true);
        (new Process(['git', 'init', '-q', '--bare'], $origin))->run();

        $seed = $this->base.'/seed';
        mkdir($seed, 0755, true);
        $run = function (array $args, string $cwd): void {
            $process = new Process(array_merge(['git'], $args), $cwd);
            $process->run();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        };
        $run(['init', '-q'], $seed);
        $run(['config', 'user.email', 'a@b.test'], $seed);
        $run(['config', 'user.name', 'Tester'], $seed);
        file_put_contents($seed.'/version.txt', 'v1');
        $run(['add', '.'], $seed);
        $run(['commit', '-q', '-m', 'first'], $seed);
        $run(['remote', 'add', 'origin', $origin], $seed);
        $run(['push', '-q', 'origin', 'HEAD:master'], $seed);

        $site = $this->base.'/atomic';
        mkdir($site.'/releases', 0755, true);
        $run(['clone', '-q', $origin, $site.'/releases/initial'], $site);
        symlink($site.'/releases/initial', $site.'/current');
        $originalTarget = realpath($site.'/releases/initial');

        Http::fake(['https://atomic.example.com/up' => Http::response('down', 503)]);

        $domain = Domain::factory()->create([
            'domain' => 'atomic.example.com',
            'type' => Domain::TYPE_PROXY,
            'document_root' => null,
            'php_version' => null,
            'app_root' => $site.'/current',
            'deploy_command' => 'echo new > new-file.txt',
            'release_strategy' => Domain::RELEASE_STRATEGY_SYMLINK,
            'health_check_url' => 'https://atomic.example.com/up',
            'deploy_requested_at' => now(),
        ]);

        $this->artisan('domains:deploy')->assertSuccessful();

        $deploy = DomainDeploy::query()->where('domain_id', $domain->getKey())->sole();

        $this->assertSame('rolled_back', $deploy->status);
        $this->assertNotNull($deploy->release_path);
        $this->assertStringContainsString($site.'/releases/', $deploy->release_path);
        $this->assertSame($originalTarget, realpath($site.'/current'));
        $this->assertStringContainsString('Restored release symlink', (string) $deploy->output);
    }
}
