<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageMail;
use App\Models\User;
use App\Services\Mail\MailDnsChecker;
use App\Services\Mail\MailuClient;
use App\Services\Operations\ServiceAgent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\TestCase;

class MailFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private function configureMailu(): void
    {
        config([
            'panel.mailu_api_url' => 'https://mail.example.test/api',
            'panel.mailu_api_token' => 'token',
            'panel.mailu_web_url' => 'https://mail.example.test',
        ]);
    }

    public function test_mailu_client_updates_a_mailbox_settings(): void
    {
        $this->configureMailu();

        Http::fake([
            'https://mail.example.test/api/v1/user/*' => Http::response(['email' => 'info@example.com']),
        ]);

        app(MailuClient::class)->updateUser('info@example.com', [
            'quota_bytes' => 2097152,
            'enabled' => true,
            'spam_enabled' => false,
            'enable_autoresponder' => true,
        ]);

        Http::assertSent(fn ($request): bool => $request->method() === 'PATCH'
            && str_ends_with($request->url(), '/api/v1/user/info%40example.com')
            && $request['quota_bytes'] === 2097152
            && $request['spam_enabled'] === false
            && $request['enable_autoresponder'] === true);
    }

    public function test_mail_dns_checker_reports_ok_missing_and_mismatch(): void
    {
        $checks = app(MailDnsChecker::class)->check([
            'mx' => '10 mail.example.com.',
            'spf' => 'v=spf1 mx ~all',
            'dkim' => 'mail._domainkey IN TXT "v=DKIM1; k=rsa; p=ABC"',
            'dmarc' => 'v=DMARC1; p=quarantine',
        ], [
            ['name' => 'example.com.', 'type' => 'MX', 'ttl' => 3600, 'content' => '10 mail.example.com.'],
            ['name' => 'example.com.', 'type' => 'TXT', 'ttl' => 3600, 'content' => '"v=spf1 a ~all"'],
            ['name' => 'mail._domainkey.example.com.', 'type' => 'TXT', 'ttl' => 3600, 'content' => '"v=DKIM1; k=rsa; p=ABC"'],
        ]);

        $byLabel = collect($checks)->keyBy('label');

        $this->assertSame('ok', $byLabel['MX']['status']);
        $this->assertSame('mismatch', $byLabel['SPF']['status']);
        $this->assertSame('ok', $byLabel['DKIM']['status']);
        $this->assertSame('missing', $byLabel['DMARC']['status']);
    }

    public function test_admin_can_update_mailbox_and_flush_queue_from_the_mail_page(): void
    {
        $this->configureMailu();
        $this->actingAs(User::factory()->create());

        Http::fake([
            'https://mail.example.test/api/v1/domain' => Http::response([['name' => 'example.com']]),
            'https://mail.example.test/api/v1/domain/example.com' => Http::response(['name' => 'example.com', 'dns_mx' => '', 'dns_spf' => '', 'dns_dkim' => '', 'dns_dmarc' => '']),
            'https://mail.example.test/api/v1/user' => Http::response([['email' => 'info@example.com', 'quota_bytes' => 1048576, 'enabled' => true, 'spam_enabled' => true, 'forward_destination' => []]]),
            'https://mail.example.test/api/v1/user/*' => Http::response(['email' => 'info@example.com']),
            'https://mail.example.test/api/v1/alias' => Http::response([]),
        ]);

        Livewire::test(ManageMail::class)
            ->call('startMailboxEdit', 'info@example.com')
            ->set('mailboxForm.quota_mb', 2048)
            ->set('mailboxForm.spam_enabled', false)
            ->set('mailboxForm.forward_enabled', true)
            ->set('mailboxForm.forward_destination', 'owner@example.com')
            ->call('saveMailboxEdit')
            ->assertSet('editingMailbox', null)
            ->assertSet('error', null);

        Http::assertSent(fn ($request): bool => $request->method() === 'PATCH'
            && $request['quota_bytes'] === 2048 * 1024 * 1024
            && $request['spam_enabled'] === false
            && $request['forward_destination'] === ['owner@example.com']);

        $this->mock(ServiceAgent::class, function (MockInterface $mock): void {
            $mock->shouldReceive('flushMailQueue')->once()->andReturn(['ok' => true]);
            $mock->shouldReceive('available')->andReturn(false);
        });

        Livewire::test(ManageMail::class)
            ->call('flushQueue')
            ->assertSet('error', null);

        $this->assertDatabaseHas('activity_logs', ['event' => 'mail.queue.flush']);
    }
}
