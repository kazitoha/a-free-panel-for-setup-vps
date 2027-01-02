<?php

namespace Tests\Feature;

use App\Filament\Pages\ActiveSessions;
use App\Filament\Pages\Connect;
use App\Filament\Pages\FileManager;
use App\Filament\Pages\Health;
use App\Filament\Pages\LogViewer;
use App\Filament\Pages\ManageBackups;
use App\Filament\Pages\ManageCache;
use App\Filament\Pages\ManageConfig;
use App\Filament\Pages\ManageDatabases;
use App\Filament\Pages\ManageMail;
use App\Filament\Pages\ManagePhpVersions;
use App\Filament\Pages\ManagePorts;
use App\Filament\Pages\ManageServices;
use App\Filament\Pages\ManageSettings;
use App\Filament\Pages\ManageUpdates;
use App\Filament\Pages\SecuritySettings;
use App\Filament\Pages\Setup;
use App\Filament\Pages\SystemSchedules;
use App\Filament\Resources\ActivityLogs\ActivityLogResource;
use App\Filament\Resources\Domains\DomainResource;
use App\Filament\Resources\Incidents\IncidentResource;
use App\Filament\Resources\ScheduledTasks\ScheduledTaskResource;
use App\Filament\Resources\Sites\SiteResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\ScheduledTask;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class AdminNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_navigation_groups_are_ordered_and_collapsed_by_default(): void
    {
        $groups = Filament::getPanel('admin')->getNavigationGroups();

        $this->assertSame(
            ['Sites', 'Monitoring', 'Security', 'Server', 'Maintenance', 'Settings'],
            array_map(fn ($group): string => $group->getLabel(), array_values($groups)),
        );

        $this->assertFalse($groups[0]->isCollapsed());
        $this->assertFalse($groups[1]->isCollapsed());
        $this->assertTrue($groups[2]->isCollapsed());
        $this->assertTrue($groups[3]->isCollapsed());
        $this->assertTrue($groups[4]->isCollapsed());
        $this->assertTrue($groups[5]->isCollapsed());
    }

    public function test_every_navigation_item_has_a_group_and_a_sort_order(): void
    {
        $items = [
            SiteResource::class => ['Sites', 1],
            DomainResource::class => ['Sites', 2],
            ManageMail::class => ['Sites', 3],
            Health::class => ['Monitoring', 1],
            IncidentResource::class => ['Monitoring', 2],
            LogViewer::class => ['Monitoring', 3],
            Setup::class => ['Server', 0],
            ManageDatabases::class => ['Server', 1],
            FileManager::class => ['Server', 2],
            ManageServices::class => ['Server', 3],
            ManageConfig::class => ['Server', 4],
            Connect::class => ['Server', 5],
            ManageBackups::class => ['Maintenance', 1],
            ManageUpdates::class => ['Maintenance', 2],
            ScheduledTaskResource::class => ['Maintenance', 3],
            SystemSchedules::class => ['Maintenance', 4],
            ManageCache::class => ['Maintenance', 5],
            ManagePhpVersions::class => ['Maintenance', 6],
            SecuritySettings::class => ['Security', 1],
            UserResource::class => ['Security', 2],
            ManagePorts::class => ['Security', 3],
            ActivityLogResource::class => ['Security', 4],
            ActiveSessions::class => ['Security', 5],
            ManageSettings::class => ['Settings', 1],
        ];

        $allowedGroups = ['Sites', 'Monitoring', 'Security', 'Server', 'Maintenance', 'Settings'];

        foreach ($items as $item => [$group, $sort]) {
            $this->assertContains($item::getNavigationGroup(), $allowedGroups);
            $this->assertSame($sort, $item::getNavigationSort(), $item);
        }
    }

    public function test_the_legacy_sites_resource_is_hidden_from_the_sidebar(): void
    {
        $this->assertFalse(SiteResource::shouldRegisterNavigation());
    }

    public function test_navigation_labels_use_the_clearer_names(): void
    {
        $this->assertSame('Health', Health::getNavigationLabel());
        $this->assertSame('Databases', ManageDatabases::getNavigationLabel());
        $this->assertSame('Firewall', ManagePorts::getNavigationLabel());
        $this->assertSame('Web server config', ManageConfig::getNavigationLabel());
        $this->assertSame('Connect', Connect::getNavigationLabel());
    }

    public function test_package_updates_badge_reads_the_cached_count_only(): void
    {
        Cache::flush();

        $this->assertNull(ManageUpdates::getNavigationBadge());

        Cache::put('package.upgradable', [
            ['name' => 'caddy', 'source' => 'apt', 'current' => '2.8.0', 'new' => '2.9.0'],
            ['name' => 'php8.4-fpm', 'source' => 'apt', 'current' => '8.4.1', 'new' => '8.4.2'],
        ], now()->addMinutes(20));

        $this->assertSame('2', ManageUpdates::getNavigationBadge());
        $this->assertSame('warning', ManageUpdates::getNavigationBadgeColor());
    }

    public function test_scheduler_badge_counts_failed_tasks(): void
    {
        $this->assertNull(ScheduledTaskResource::getNavigationBadge());

        ScheduledTask::query()->create([
            'name' => 'Broken task',
            'command' => 'false',
            'cron_expression' => '* * * * *',
            'is_active' => true,
            'last_status' => 'failed',
        ]);

        ScheduledTask::query()->create([
            'name' => 'Healthy task',
            'command' => 'true',
            'cron_expression' => '* * * * *',
            'is_active' => true,
            'last_status' => 'success',
        ]);

        $this->assertSame('1', ScheduledTaskResource::getNavigationBadge());
        $this->assertSame('danger', ScheduledTaskResource::getNavigationBadgeColor());
    }
}
