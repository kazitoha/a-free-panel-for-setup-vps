<?php

namespace Tests\Feature;

use App\Models\Domain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeployWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_webhook_queues_a_deploy_for_an_authenticated_domain(): void
    {
        $domain = Domain::factory()->create([
            'domain' => 'example.com',
            'deploy_command' => 'git pull',
            'auto_deploy_enabled' => true,
            'deploy_branch' => 'main',
        ]);

        $response = $this->postJson('/api/deploy/example.com/'.$domain->deploy_webhook_token, [
            'ref' => 'refs/heads/main',
        ]);

        $response->assertStatus(202)->assertJson(['ok' => true, 'queued' => true, 'status' => 'queued']);

        $domain->refresh();
        $this->assertSame('queued', $domain->deploy_status);
        $this->assertNotNull($domain->deploy_requested_at);
        $this->assertDatabaseHas('activity_logs', ['event' => 'domain.deploy.webhook']);
    }

    public function test_webhook_ignores_pushes_to_other_branches(): void
    {
        $domain = Domain::factory()->create([
            'domain' => 'example.com',
            'deploy_command' => 'git pull',
            'auto_deploy_enabled' => true,
            'deploy_branch' => 'main',
        ]);

        $this->postJson('/api/deploy/example.com/'.$domain->deploy_webhook_token, [
            'ref' => 'refs/heads/feature',
        ])->assertOk()->assertJson(['queued' => false]);

        $this->assertNull($domain->fresh()->deploy_requested_at);
    }

    public function test_webhook_rejects_invalid_tokens_and_disabled_auto_deploy(): void
    {
        $domain = Domain::factory()->create([
            'domain' => 'example.com',
            'deploy_command' => 'git pull',
            'auto_deploy_enabled' => false,
        ]);

        $this->postJson('/api/deploy/example.com/wrong-token')->assertNotFound();
        $this->postJson('/api/deploy/example.com/'.$domain->deploy_webhook_token)
            ->assertStatus(409)
            ->assertJson(['ok' => false]);
    }

    public function test_webhook_verifies_the_optional_hmac_signature(): void
    {
        $domain = Domain::factory()->create([
            'domain' => 'example.com',
            'deploy_command' => 'git pull',
            'auto_deploy_enabled' => true,
        ]);

        $payload = json_encode(['ref' => 'refs/heads/main']);
        $signature = 'sha256='.hash_hmac('sha256', $payload, (string) $domain->deploy_webhook_token);

        $this->call('POST', '/api/deploy/example.com/'.$domain->deploy_webhook_token, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=deadbeef',
        ], $payload)->assertStatus(401);

        $this->call('POST', '/api/deploy/example.com/'.$domain->deploy_webhook_token, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $payload)->assertStatus(202);
    }
}
