<?php

namespace App\Http\Controllers;

use App\Services\Hosting\PhpMyAdminSso;
use App\Services\Support\ActivityLogger;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Throwable;

class PhpMyAdminSignonController extends Controller
{
    public function __invoke(Request $request, PhpMyAdminSso $sso): RedirectResponse
    {
        $user = $request->user();

        abort_unless($user?->isAdmin() ?? false, 403);

        $previous = $request->cookie(PhpMyAdminSso::SESSION_NAME);
        $previous = is_string($previous) ? $previous : null;

        if ($sso->sessionHasError($previous)) {
            $sso->destroySession($previous);

            Notification::make()
                ->title('phpMyAdmin could not sign in')
                ->body('Check DB_ADMIN_USERNAME and DB_ADMIN_PASSWORD in the server .env file.')
                ->danger()
                ->send();

            return redirect()
                ->to($sso->databasesUrl())
                ->withCookie($sso->forgetCookie());
        }

        $sso->destroySession($previous);

        try {
            $sessionId = $sso->createSession();
        } catch (Throwable $exception) {
            report($exception);

            Notification::make()
                ->title('phpMyAdmin is not ready')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return redirect()->to($sso->databasesUrl());
        }

        app(ActivityLogger::class)->log(
            'phpmyadmin.open',
            'Opened phpMyAdmin',
            [],
            subject: $user,
        );

        return redirect()
            ->away($sso->phpMyAdminUrl())
            ->withCookie(cookie(
                PhpMyAdminSso::SESSION_NAME,
                $sessionId,
                0,
                '/',
                null,
                $sso->cookieSecure(),
                true,
                false,
                'lax',
            ));
    }

    public function logout(Request $request, PhpMyAdminSso $sso): RedirectResponse
    {
        $sessionId = $request->cookie(PhpMyAdminSso::SESSION_NAME);
        $sso->destroySession(is_string($sessionId) ? $sessionId : null);

        return redirect()
            ->to($sso->databasesUrl())
            ->withCookie($sso->forgetCookie());
    }
}
