<?php

namespace App\Http\Responses;

use App\Filament\Pages\Setup;
use App\Models\User;
use App\Services\Operations\ServerSetup;
use Filament\Auth\Http\Responses\Contracts\LoginResponse as Responsable;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Livewire\Features\SupportRedirects\Redirector;

class LoginResponse implements Responsable
{
    public function toResponse($request): RedirectResponse|Redirector
    {
        $user = Filament::auth()->user();
        $setup = app(ServerSetup::class);

        if ($user instanceof User && $setup->shouldShowOnboarding($user)) {
            return redirect()->to(Setup::getUrl());
        }

        return redirect()->intended(Filament::getUrl());
    }
}
