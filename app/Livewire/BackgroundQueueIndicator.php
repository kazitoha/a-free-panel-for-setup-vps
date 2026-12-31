<?php

namespace App\Livewire;

use App\Services\Operations\BackgroundQueue;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * Topbar badge and dropdown that follows every queued / running / finished
 * panel background job. Polling only reads database rows; it never shells out.
 */
class BackgroundQueueIndicator extends Component
{
    public function render(): View
    {
        return view('livewire.background-queue-indicator', [
            'queue' => app(BackgroundQueue::class)->snapshot(),
        ]);
    }
}
