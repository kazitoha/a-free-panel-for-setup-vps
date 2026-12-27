<?php

namespace App\Services\Alerting;

use App\Models\AlertChannel;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class WebhookSender
{
    public function send(AlertChannel $channel, string $title, string $body): bool
    {
        $url = trim((string) data_get($channel->config, 'url', ''));

        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $token = trim((string) data_get($channel->config, 'token', ''));

        $request = Http::timeout(10)->acceptJson();

        if ($token !== '') {
            $request = $request->withToken($token);
        }

        $response = $request->post($url, [
            'title' => Str::limit($title, 300),
            'body' => Str::limit($body, 5000),
            'source' => config('app.name'),
            'timestamp' => now()->toIso8601String(),
        ]);

        return $response->successful();
    }
}
