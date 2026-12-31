<?php

namespace App\Http\Controllers;

use App\Services\Backups\GoogleDrive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class GoogleDriveOAuthController extends Controller
{
    public function redirect(Request $request, GoogleDrive $googleDrive): RedirectResponse
    {
        abort_unless($request->user()?->isAdmin() ?? false, 403);

        if (! $googleDrive->hasOAuthCredentials()) {
            return redirect()
                ->route('filament.admin.pages.backups')
                ->with('error', 'Google OAuth credentials are not configured on the server.');
        }

        $state = Str::random(48);
        session(['google_drive_oauth_state' => $state]);

        return redirect()->away($googleDrive->authorizationUrl($state));
    }

    public function callback(Request $request, GoogleDrive $googleDrive): RedirectResponse
    {
        abort_unless($request->user()?->isAdmin() ?? false, 403);

        $expectedState = $request->session()->pull('google_drive_oauth_state');
        $state = $request->query('state');

        if (! is_string($expectedState) || ! is_string($state) || ! hash_equals($expectedState, $state)) {
            abort(403);
        }

        if ($request->filled('error')) {
            return redirect()
                ->route('filament.admin.pages.backups')
                ->with('error', 'Google Drive connection was cancelled.');
        }

        $validated = $request->validate([
            'code' => ['required', 'string'],
        ]);

        try {
            $googleDrive->connect($validated['code']);
        } catch (RuntimeException $exception) {
            report($exception);

            return redirect()
                ->route('filament.admin.pages.backups')
                ->with('error', $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);

            return redirect()
                ->route('filament.admin.pages.backups')
                ->with('error', 'Could not connect Google Drive. Check the OAuth configuration and try again.');
        }

        return redirect()
            ->route('filament.admin.pages.backups')
            ->with('success', 'Google Drive connected successfully.');
    }
}
