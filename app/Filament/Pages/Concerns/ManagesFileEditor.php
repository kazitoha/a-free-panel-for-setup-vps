<?php

namespace App\Filament\Pages\Concerns;

use App\Services\Files\FileManager as FileManagerService;
use Filament\Notifications\Notification;
use Throwable;

/**
 * Inline text editor state and actions for the File manager page.
 */
trait ManagesFileEditor
{
    public bool $editorOpen = false;

    public string $editorPath = '';

    public string $editorContents = '';

    public function openFile(string $path, FileManagerService $files): void
    {
        try {
            $this->editorContents = $files->read($this->root, $path);
        } catch (Throwable $exception) {
            $this->notifyError($exception);

            return;
        }

        $this->editorPath = $path;
        $this->editorOpen = true;
        $this->closePanels();
        $this->cancelRename();
    }

    public function saveFile(FileManagerService $files): void
    {
        $this->validate([
            'editorContents' => ['present', 'string', 'max:5242880'],
        ]);

        try {
            $files->write($this->root, $this->editorPath, $this->editorContents);
        } catch (Throwable $exception) {
            $this->notifyError($exception);

            return;
        }

        $this->audit('file.update', 'Edited file '.$this->editorPath, [
            'root' => $this->root,
            'path' => $this->editorPath,
            'bytes' => strlen($this->editorContents),
        ]);

        $this->refreshEntries($files);

        Notification::make()
            ->title('File saved')
            ->body($this->editorPath)
            ->success()
            ->send();
    }

    public function closeEditor(): void
    {
        $this->editorOpen = false;
        $this->editorPath = '';
        $this->editorContents = '';
        $this->resetValidation('editorContents');
    }

    public function editorLanguage(): string
    {
        return match (strtolower(pathinfo($this->editorPath, PATHINFO_EXTENSION))) {
            'php', 'phtml' => 'php',
            'js', 'mjs', 'cjs', 'ts' => 'javascript',
            'css' => 'css',
            'html', 'htm' => 'html',
            'json' => 'json',
            'md', 'markdown' => 'markdown',
            default => 'text',
        };
    }
}
