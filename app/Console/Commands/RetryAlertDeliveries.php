<?php

namespace App\Console\Commands;

use App\Services\Alerting\AlertService;
use Illuminate\Console\Command;

class RetryAlertDeliveries extends Command
{
    protected $signature = 'alerts:retry';

    protected $description = 'Retry alert deliveries that failed and whose backoff has elapsed';

    public function handle(AlertService $alerts): int
    {
        $result = $alerts->retryDue();

        if ($result['sent'] === 0 && $result['failed'] === 0) {
            $this->line('No alert deliveries to retry.');

            return self::SUCCESS;
        }

        $this->line("Alert retries: {$result['sent']} sent, {$result['failed']} still failing.");

        return self::SUCCESS;
    }
}
