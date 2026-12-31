<?php

namespace App\Filament\Pages\Concerns;

use Livewire\Attributes\Url;

/**
 * Shared url-backed tab state for custom panel pages. The using page defines
 * a TABS constant with the allowed tab keys.
 */
trait InteractsWithPanelTabs
{
    #[Url(as: 'tab')]
    public string $tab = '';

    public function setTab(string $tab): void
    {
        if (in_array($tab, static::TABS, true)) {
            $this->tab = $tab;
        }
    }

    protected function initializePanelTab(string $default): void
    {
        if (! in_array($this->tab, static::TABS, true)) {
            $this->tab = $default;
        }
    }
}
