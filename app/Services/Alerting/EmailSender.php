<?php

namespace App\Services\Alerting;

use App\Models\AlertChannel;
use Illuminate\Support\Facades\Mail;

class EmailSender
{
    public function send(AlertChannel $channel, string $title, string $body): bool
    {
        $recipients = array_values(array_filter((array) data_get($channel->config, 'to', [])));

        if ($recipients === []) {
            return false;
        }

        Mail::raw($body, function ($message) use ($recipients, $title): void {
            $message->to($recipients)->subject('[VPS Panel] '.$title);
        });

        return true;
    }
}
