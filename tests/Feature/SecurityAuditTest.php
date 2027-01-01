<?php

namespace Tests\Feature;

use App\Filament\Widgets\SecurityHealthScore;
use App\Models\ActivityLog;
use App\Models\LocalBackup;
use App\Models\Site;
use App\Models\User;
use App\Services\Security\SecurityAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class SecurityAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['hashing.bcrypt.rounds' => 4]);
        Cache::flush();
    }

    private function cacheSystemSnapshot(bool $fail2ban = true, array $disabled = ['exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen']): void
    {
        Cache::put(SecurityAudit::SYSTEM_CACHE_KEY, [
            'checked_at' => now()->toIso8601String(),
            'fail2ban_active' => $fail2ban,
            'php_disabled_functions' => $disabled,
            'php_config_found' => true,
            'php_config_files' => ['/etc/php/8.4/fpm/php.ini'],
        ], now()->addDay());
    }

    private function cacheFirewallSnapshot(array $listeners = [], array $rules = [], string $defaultIncoming = 'deny'): void
    {
        Cache::put('firewall.snapshot', [
            'available' => true,
            'active' => true,
            'default_incoming' => $defaultIncoming,
            'default_outgoing' => 'allow',
            'ssh_ports' => [22],
            'rules' => $rules,
            'fail2ban_rules' => 0,
            'unmanaged_rules' => 0,
            'listeners' => $listeners,
            'error' => null,
            'updated_at' => now()->toIso8601String(),
        ], now()->addMinutes(2));
    }

    private function strongAdmin(bool $twoFactor = true): User
    {
        $admin = User::factory()->create([
            'password' => Hash::make('Str0ng-Unique-Passphrase-2027!'),
        ]);

        if ($twoFactor) {
            $admin->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        }

        return $admin;
    }

    private function recentBackup(): LocalBackup
    {
        return LocalBackup::query()->create([
            'requested_by' => 'admin',
            'type' => 'database',
            'target' => 'site_db',
            'status' => 'success',
            'file_name' => 'site_db.sql.gz',
            'completed_at' => now()->subHours(2),
        ]);
    }

    public function test_php_ini_parser_ignores_commented_and_empty_directives(): void
    {
        $contents = <<<'INI'
;disable_functions = system
; extension_dir. Defining 'disable_functions' or 'disable_classes' will not
; anything that's acceptable in, exec, passthru, popen
disable_functions =
;disable_functions = shell_exec
INI;

        $this->assertSame([], SecurityAudit::parseDisabledFunctions($contents));
        $this->assertNull(SecurityAudit::parseDisabledFunctions(";disable_functions = exec,system\n"));
        $this->assertSame(
            ['exec', 'shell_exec', 'popen'],
            SecurityAudit::parseDisabledFunctions('php_admin_value[disable_functions] = exec,shell_exec,popen'),
        );
    }

    public function test_healthy_panel_scores_100_and_report_is_cached(): void
    {
        $this->cacheSystemSnapshot();
        $this->cacheFirewallSnapshot();
        $this->strongAdmin();
        $this->recentBackup();

        $report = app(SecurityAudit::class)->report();

        $this->assertSame(100, $report['score']);
        $this->assertSame('A', $report['grade']);
        $this->assertSame('good', $report['status']);
        $this->assertSame('No critical security findings.', $report['summary']);
        $this->assertCount(8, $report['checks']);

        foreach ($report['checks'] as $check) {
            $this->assertSame('pass', $check['status'], $check['key'].' should pass: '.$check['detail']);
        }

        $cached = Cache::get(SecurityAudit::REPORT_CACHE_KEY);
        $this->assertIsArray($cached);
        $this->assertSame($report['generated_at'], $cached['generated_at']);

        // Mutate state and confirm the cached report is served without recomputing.
        LocalBackup::query()->delete();

        $second = app(SecurityAudit::class)->report();
        $this->assertSame($report['generated_at'], $second['generated_at']);
        $this->assertSame(100, $second['score']);
    }

    public function test_failing_checks_reduce_the_score_and_include_actions(): void
    {
        $this->cacheSystemSnapshot(fail2ban: false, disabled: []);
        $this->cacheFirewallSnapshot(
            listeners: [['port' => 3306, 'address' => '0.0.0.0', 'protocol' => 'tcp']],
            rules: [['action' => 'allow', 'port' => 3306, 'protocol' => 'tcp']],
            defaultIncoming: 'deny',
        );
        User::factory()->create(['password' => Hash::make('password')]);

        $report = app(SecurityAudit::class)->report();
        $checks = collect($report['checks'])->keyBy('key');

        $this->assertSame('fail', $checks['admin_password']['status']);
        $this->assertStringContainsString('Default/weak password', $checks['admin_password']['detail']);
        $this->assertNotNull($checks['admin_password']['action']['url']);

        $this->assertSame('fail', $checks['two_factor']['status']);
        $this->assertStringStartsWith('0/1 admin accounts', $checks['two_factor']['detail']);

        $this->assertSame('fail', $checks['backup_age']['status']);
        $this->assertSame('fail', $checks['open_ports']['status']);
        $this->assertStringContainsString('3306', $checks['open_ports']['detail']);
        $this->assertSame('fail', $checks['php_fpm']['status']);
        $this->assertSame('fail', $checks['fail2ban']['status']);

        $this->assertSame(23, $report['score']);
        $this->assertSame('F', $report['grade']);
        $this->assertSame('critical', $report['status']);
        $this->assertStringContainsString('6 critical security findings need attention.', $report['summary']);
    }

    public function test_risky_port_explicitly_opened_in_the_firewall_is_flagged_as_exposed(): void
    {
        $this->cacheSystemSnapshot();
        $this->cacheFirewallSnapshot(
            listeners: [['port' => 3306, 'address' => '0.0.0.0', 'protocol' => 'tcp']],
            rules: [['action' => 'allow', 'port' => 3306, 'protocol' => 'tcp']],
            defaultIncoming: 'deny',
        );
        $this->strongAdmin();
        $this->recentBackup();

        $report = app(SecurityAudit::class)->report();
        $check = collect($report['checks'])->firstWhere('key', 'open_ports');

        $this->assertSame('fail', $check['status']);
    }

    public function test_security_audit_command_caches_report_and_logs_only_when_findings_change(): void
    {
        $this->artisan('security:audit')
            ->expectsOutputToContain('Security score:')
            ->assertSuccessful();

        $this->assertNotNull(Cache::get(SecurityAudit::REPORT_CACHE_KEY));
        $this->assertIsArray(Cache::get(SecurityAudit::SYSTEM_CACHE_KEY));
        $this->assertSame(1, ActivityLog::query()->where('event', 'security.audit')->count());

        $this->artisan('security:audit')->assertSuccessful();
        $this->assertSame(1, ActivityLog::query()->where('event', 'security.audit')->count());

        Site::query()->create([
            'name' => 'expiring.example',
            'url' => 'https://expiring.example',
            'type' => 'static',
            'is_active' => true,
            'last_status_code' => 200,
            'last_checked_at' => now(),
            'ssl_expires_at' => now()->addDays(2),
        ]);

        $this->artisan('security:audit')->assertSuccessful();
        $this->assertSame(2, ActivityLog::query()->where('event', 'security.audit')->count());

        $log = ActivityLog::query()->where('event', 'security.audit')->latest('id')->firstOrFail();
        $this->assertSame('System', $log->actor);
        $this->assertArrayHasKey('score', $log->properties);
        $this->assertArrayHasKey('grade', $log->properties);
    }

    public function test_widget_renders_the_cached_report_without_recomputing(): void
    {
        $this->actingAs(User::factory()->create());

        Cache::put(SecurityAudit::REPORT_CACHE_KEY, [
            'score' => 77,
            'grade' => 'C',
            'status' => 'warning',
            'summary' => 'Cached summary for the widget.',
            'generated_at' => now()->toIso8601String(),
            'checks' => [[
                'key' => 'two_factor',
                'label' => 'Two-factor authentication',
                'status' => 'warn',
                'detail' => '1/2 admin accounts protect sign-in with an authenticator app.',
                'weight' => 10,
                'action' => ['label' => 'Manage 2FA', 'url' => 'https://panel.example/admin/active-sessions'],
            ]],
        ], now()->addMinutes(20));

        Livewire::test(SecurityHealthScore::class)
            ->assertSee('Security health score')
            ->assertSee('77')
            ->assertSee('Grade C')
            ->assertSee('Cached summary for the widget.')
            ->assertSee('Two-factor authentication')
            ->assertSee('Manage 2FA');
    }
}
