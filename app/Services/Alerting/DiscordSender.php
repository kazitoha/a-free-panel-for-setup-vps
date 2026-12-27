<?php

namespace App\Services\Alerting;

use App\Models\AlertChannel;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class DiscordSender
{
    public function send(AlertChannel $channel, string $title, string $body): bool
    {
        $url = trim((string) data_get($channel->config, 'webhook_url', ''));

        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $response = Http::timeout(10)->post($url, [
            'content' => '**'.Str::limit($title, 300).'**'."\n".Str::limit($body, 1800),
            'allowed_mentions' => ['parse' => []],
        ]);

        return $response->successful();
    }
}
