<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\DomainDeploy;
use App\Models\Incident;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class DomainDeployHistoryTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/panel-deploy-history-'.bin2hex(random_bytes(5));
        mkdir($this->root, 0755, true);
        file_put_contents($this->root.'/marker.txt', 'ok');

        config(['panel.domain_roots' => [$this->root]]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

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

    public function test_successful_deploy_is_recorded_in_history_with_git_safe_directory_env(): void
    {
        $this->actingAs(User::factory()->create());

        $domain = $this->domain([
            'deploy_command' => 'printf "%s|" "$GIT_CONFIG_KEY_0" "$GIT_CONFIG_VALUE_0" && echo deployed',
            'deploy_requested_at' => now(),
            'deploy_requested_by' => 'admin@example.test',
        ]);

        $this->artisan('domains:deploy')->assertSuccessful();

        $deploy = DomainDeploy::query()->where('domain_id', $domain->getKey())->sole();

        $this->assertSame('success', $deploy->status);
        $this->assertSame(0, $deploy->exit_code);
        $this->assertSame('admin@example.test', $deploy->requested_by);
        $this->assertNotNull($deploy->started_at);
        $this->assertNotNull($deploy->finished_at);
        $this->assertNotNull($deploy->duration_ms);
        $this->assertStringContainsString('safe.directory|'.$this->root, (string) $deploy->output);
        $this->assertFalse(Incident::query()->where('key', 'domain:deploy:'.$domain->getKey())->exists());
    }

    public function test_failed_deploy_raises_an_incident_and_success_resolves_it(): void
    {
        $domain = $this->domain([
            'deploy_command' => 'echo "Permission denied"; exit 2',
            'deploy_requested_at' => now(),
        ]);

        $this->artisan('domains:deploy')->assertSuccessful();

        $deploy = DomainDeploy::query()->where('domain_id', $domain->getKey())->latest('id')->first();
        $this->assertSame('failed', $deploy->status);
        $this->assertSame(2, $deploy->exit_code);
        $this->assertStringContainsString('Hint: the deploy command runs as www-data', (string) $deploy->output);

        $incident = Incident::query()->where('key', 'domain:deploy:'.$domain->getKey())->sole();
        $this->assertTrue($incident->isOpen());
        $this->assertSame('critical', $incident->severity);
        $this->assertSame('deploy', $incident->type);

        $domain->fresh()->update([
            'deploy_command' => 'echo fine',
            'deploy_requested_at' => now(),
        ]);

        $this->artisan('domains:deploy')->assertSuccessful();

        $this->assertFalse($incident->refresh()->isOpen());
        $this->assertSame(2, DomainDeploy::query()->where('domain_id', $domain->getKey())->count());
        $this->assertSame('success', $domain->fresh()->deploy_status);
    }

    public function test_deploy_history_is_related_to_the_domain(): void
    {
        $domain = $this->domain();

        $domain->deploys()->create([
            'status' => 'failed',
            'command' => 'false',
            'output' => 'boom',
            'exit_code' => 1,
            'started_at' => now(),
            'finished_at' => now(),
        ]);

        $this->assertCount(1, $domain->fresh()->deploys);
    }
}
