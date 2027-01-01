<?php

namespace App\Console\Commands;

use App\Services\Files\FilePermissionManager;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('files:permissions')]
#[Description('Apply queued file manager permission/chown changes through the restricted helper')]
class ApplyFilePermissions extends Command
{
    public function handle(FilePermissionManager $permissions): int
    {
        $processed = $permissions->processRequested();

        if ($processed > 0) {
            $this->line("Processed {$processed} permission change(s).");
        }

        return self::SUCCESS;
    }
}
