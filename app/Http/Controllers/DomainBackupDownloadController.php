<?php

namespace App\Http\Controllers;

use App\Models\DomainBackup;
use App\Services\Domains\DomainBackupManager;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DomainBackupDownloadController extends Controller
{
    public function __invoke(DomainBackup $backup, DomainBackupManager $backups): BinaryFileResponse|RedirectResponse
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
