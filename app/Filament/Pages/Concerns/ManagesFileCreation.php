<?php

namespace App\Filament\Pages\Concerns;

use App\Services\Files\FileManager as FileManagerService;
use App\Services\Files\UploadSettings;
use Filament\Notifications\Notification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Throwable;

/**
 * Creating files/folders and uploading files in the File manager page.
 */
trait ManagesFileCreation
{
    public string $newName = '';

    public ?string $creating = null;

    public bool $uploadOpen = false;

    /**
     * @var list<UploadedFile>
     */
    public array $uploads = [];

    public function beginCreate(string $type): void
    {
        if (! in_array($type, ['file', 'folder'], true)) {
            return;
        }

        $this->creating = $type;
        $this->uploadOpen = false;
        $this->newName = '';
        $this->cancelRename();
        $this->resetValidation();
    }

    public function cancelCreate(): void
    {
        $this->creating = null;
        $this->newName = '';
        $this->resetValidation();
    }

    public function toggleUpload(): void
    {
        $this->uploadOpen = ! $this->uploadOpen;

        if ($this->uploadOpen) {
            $this->creating = null;
            $this->resetValidation();
        } else {
            $this->uploads = [];
            $this->resetValidation();
        }
    }

    public function createFile(FileManagerService $files): void
    {
        $this->validateNewName();

        $relative = $files->join($this->path, trim($this->newName));

        try {
            $files->createFile($this->root, $relative);
        } catch (Throwable $exception) {
            $this->notifyError($exception);

            return;
        }

        $this->audit('file.create', 'Created file '.$relative);

        $this->newName = '';
        $this->creating = null;
        $this->resetValidation();
        $this->refreshEntries($files);
        $this->openFile($relative, $files);
    }

    public function createFolder(FileManagerService $files): void
    {
        $this->validateNewName();

        $relative = $files->join($this->path, trim($this->newName));

        try {
            $files->createDirectory($this->root, $relative);
        } catch (Throwable $exception) {
            $this->notifyError($exception);

            return;
        }

        $this->audit('file.create_directory', 'Created folder '.$relative);

        $this->newName = '';
        $this->creating = null;
        $this->resetValidation();
        $this->refreshEntries($files);

        Notification::make()
            ->title('Folder created')
            ->success()
            ->send();
    }

    public function uploadFiles(FileManagerService $files): void
    {
        $this->validate([
            'uploads' => ['required', 'array', 'min:1'],
            'uploads.*' => ['file', 'max:'.app(UploadSettings::class)->maxKilobytes()],
        ]);

        $saved = [];
        $errors = [];

        foreach ($this->uploads as $upload) {
            if (! $upload instanceof UploadedFile) {
                continue;
            }

            try {
                $saved[] = $files->upload($this->root, $this->path, $upload);
            } catch (Throwable $exception) {
                $errors[] = $upload->getClientOriginalName().': '.$exception->getMessage();
            }
        }

        $this->uploads = [];
        $this->uploadOpen = false;
        $this->resetValidation('uploads');
        $this->refreshEntries($files);

        if ($saved !== []) {
            $this->audit('file.upload', 'Uploaded '.count($saved).' '.Str::plural('file', count($saved)).' to '.($this->path === '' ? '/' : $this->path), [
                'root' => $this->root,
                'directory' => $this->path,
                'files' => $saved,
            ]);
        }

        if ($errors !== []) {
            Notification::make()
                ->title($saved === [] ? 'Upload failed' : 'Some files were not uploaded')
                ->body(implode("\n", $errors))
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title(count($saved).' '.Str::plural('file', count($saved)).' uploaded')
            ->success()
            ->send();
    }

    private function validateNewName(): void
    {
        $this->validate([
            'newName' => ['required', 'string', 'max:255'],
        ]);
    }
}
