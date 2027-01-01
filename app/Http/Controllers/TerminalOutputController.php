<?php

namespace App\Http\Controllers;

use App\Models\TerminalCommand;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TerminalOutputController extends Controller
{
    public function __invoke(TerminalCommand $terminalCommand): StreamedResponse|RedirectResponse
    {
        if (! auth()->check()) {
            return redirect()->route('filament.admin.auth.login');
        }

        abort_unless(auth()->user()?->isAdmin() ?? false, 403);

        $fileName = 'terminal-command-'.$terminalCommand->getKey().'.txt';

        $body = '$ '.$terminalCommand->command."\n\n".((string) $terminalCommand->output !== '' ? $terminalCommand->output : '(no output)');

        if ($terminalCommand->exit_code !== null) {
            $body .= "\n\n[exit ".$terminalCommand->exit_code.']';
        }

        return response()->streamDownload(function () use ($body): void {
            echo $body;
        }, $fileName, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
