<?php

namespace App\Console\Commands;

use App\Services\Connect\ConnectAgent;
use App\Services\Connect\ConnectSyncManager;
use Illuminate\Console\Command;

class ApplyConnectSync extends Command
{
    protected $signature = 'connect:apply';

    protected $description = 'Apply the approved sync plan (MySQL master/replica + Syncthing) with the connected server';

    public function handle(ConnectSyncManager $sync, ConnectAgent $agent): int
    {
        $peer = $sync->peer();

        if ($peer === null || ! $peer->isConnected()) {
            return self::SUCCESS;
        }

        if (in_array($peer->sync_status, [ConnectSyncManager::STATUS_SYNCED, ConnectSyncManager::STATUS_FAILED], true)) {
            return self::SUCCESS;
        }

        if (! $agent->available() && $peer->sync_status !== ConnectSyncManager::STATUS_WAITING) {
            $this->warn('panel-connect helper is not installed — sync cannot be applied');
        }

        $sync->apply($peer);

        $peer->refresh();

        $this->line(sprintf('connect sync: %s%s', $peer->sync_status ?? 'idle', $peer->sync_error ? ' — '.$peer->sync_error : ''));

        return $peer->sync_status === ConnectSyncManager::STATUS_FAILED ? self::FAILURE : self::SUCCESS;
    }
}
