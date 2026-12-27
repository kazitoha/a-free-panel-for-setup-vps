<?php

namespace App\Services\Alerting;

use App\Models\AlertChannel;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class SlackSender
{
    public function send(AlertChannel $channel, string $title, string $body): bool
    {
        $url = trim((string) data_get($channel->config, 'webhook_url', ''));

        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $response = Http::timeout(10)->post($url, [
            'text' => '*'.Str::limit($title, 300).'*'."\n".Str::limit($body, 3500)
                ."\n_".config('app.name').' · '.now()->format('Y-m-d H:i').'_',
        ]);

        return $response->successful();
    }
}
