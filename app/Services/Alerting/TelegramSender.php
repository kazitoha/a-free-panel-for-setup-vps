<?php

namespace App\Services\Alerting;

use App\Models\AlertChannel;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class TelegramSender
{
    public function send(AlertChannel $channel, string $title, string $body): bool
    {
        $token = (string) data_get($channel->config, 'bot_token', '');
        $chatId = (string) data_get($channel->config, 'chat_id', '');

        if ($token === '' || $chatId === '') {
            return false;
        }

        $text = '<b>'.e($title).'</b>'."\n\n".e(Str::limit($body, 3500))
            ."\n\n<i>".e(config('app.name').' · '.now()->format('Y-m-d H:i')).'</i>';

        $response = Http::timeout(10)
            ->asForm()
            ->post("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id' => $chatId,
                'text' => $text,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ]);

        return $response->successful() && $response->json('ok') === true;
    }
}
