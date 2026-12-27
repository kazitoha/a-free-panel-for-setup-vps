<?php

namespace App\Services\Connect;

class SyncthingClientFactory
{
    public function make(string $apiKey): SyncthingClient
    {
        return new SyncthingClient($apiKey);
    }
}
