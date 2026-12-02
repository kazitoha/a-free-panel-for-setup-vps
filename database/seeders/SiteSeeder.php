<?php

namespace Database\Seeders;

use App\Models\Site;
use Illuminate\Database\Seeder;

class SiteSeeder extends Seeder
{
    public function run(): void
    {
        $sites = [
            ['name' => 'SMAIT SaaS', 'url' => 'https://smaitbd.com', 'type' => 'laravel', 'document_root' => '/var/www/smaitbd.com/public', 'php_version' => '8.4', 'sort_order' => 1],
            ['name' => 'Village Market', 'url' => 'https://villagemarket-bd.com', 'type' => 'laravel', 'document_root' => '/var/www/villagemarket-bd.com/public', 'php_version' => '8.4', 'sort_order' => 2],
            ['name' => 'EMBAAC', 'url' => 'https://embaac.du.ac.bd', 'type' => 'laravel', 'document_root' => '/var/www/embaac.du.ac.bd/public', 'php_version' => '8.4', 'sort_order' => 3],
            ['name' => 'Bin Taskshaper', 'url' => 'https://bin.taskshaper.xyz', 'type' => 'php', 'document_root' => '/var/www/bin.taskshaper.xyz', 'php_version' => '5.6', 'sort_order' => 4],
            ['name' => 'MIS FBS-DU', 'url' => 'https://mis.fbs-du.com', 'type' => 'proxy', 'sort_order' => 5],
            ['name' => 'Mailu Web', 'url' => 'https://mail.smaitbd.com', 'type' => 'mail', 'sort_order' => 6],
            ['name' => 'VPS Panel', 'url' => 'https://panel.smaitbd.com', 'type' => 'laravel', 'document_root' => '/var/www/panel.smaitbd.com/public', 'php_version' => '8.4', 'sort_order' => 7],
            ['name' => 'BRGSC', 'url' => 'https://brgsc.edu.bd', 'type' => 'tenant', 'sort_order' => 8],
            ['name' => 'MRRHS', 'url' => 'https://mrrhs.edu.bd', 'type' => 'tenant', 'sort_order' => 9],
            ['name' => 'Pirijpur HS', 'url' => 'https://pirijpurhs.edu.bd', 'type' => 'tenant', 'sort_order' => 10],
            ['name' => 'DSHS 110252', 'url' => 'https://dshs110252.edu.bd', 'type' => 'tenant', 'sort_order' => 11],
            ['name' => 'DSI', 'url' => 'https://dsi.smaitbd.com', 'type' => 'tenant', 'sort_order' => 12],
        ];

        foreach ($sites as $site) {
            Site::updateOrCreate(['url' => $site['url']], $site);
        }
    }
}
