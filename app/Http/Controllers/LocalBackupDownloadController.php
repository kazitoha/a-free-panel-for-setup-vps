<?php

namespace App\Http\Controllers;

use App\Models\LocalBackup;
use App\Services\Backups\LocalBackupManager;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class LocalBackupDownloadController extends Controller
{
    public function __invoke(LocalBackup $backup, LocalBackupManager $backups): BinaryFileResponse|RedirectResponse
    {
        if (! auth()->check()) {
            return redirect()->route('filament.admin.auth.login');
        }

        abort_unless(auth()->user()?->isAdmin() ?? false, 403);

        $path = $backups->pathFor($backup);

        abort_if($path === null, 404);

        return response()->download($path, $backup->file_name ?: basename($path));
    }
}
