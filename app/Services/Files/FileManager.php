<?php

namespace App\Services\Files;

use FilesystemIterator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;
use ZipArchive;

class FileManager
{
    public const MAX_EDITABLE_BYTES = 2 * 1024 * 1024;

    public const MAX_WRITE_BYTES = 5 * 1024 * 1024;

    public const MAX_ARCHIVE_BYTES = 512 * 1024 * 1024;

    /**
     * @param  list<string>|null  $roots
     * @param  list<string>|null  $protected
     */
    public function __construct(
        private ?array $roots = null,
        private ?array $protected = null,
        private ?string $trashPath = null,
    ) {}

    /**
     * Absolute directories the manager is allowed to touch, keyed by path.
     *
     * @return array<string, string>
     */
    public function roots(): array
    {
        $paths = $this->roots ?? config('panel.file_manager_roots', []);

        if (! is_array($paths) || $paths === []) {
            $paths = array_values(array_filter([
                is_dir('/var/www') ? '/var/www' : null,
                base_path(),
            ]));
        }

        $roots = [];

        foreach ($paths as $path) {
            if (! is_string($path) || trim($path) === '') {
                continue;
            }

            $realPath = realpath($path);

            if ($realPath === false || ! is_dir($realPath)) {
                continue;
            }

            $roots[$realPath] = $realPath;
        }

        return $roots;
    }

    public function rootLabel(string $root): string
    {
        return basename($root) ?: $root;
    }

    /**
     * @return list<array{name: string, path: string, is_directory: bool, is_link: bool, link_target: string|null, size: int|null, permissions: string, owner: string, modified_at: string, editable: bool, protected: bool}>
     */
    public function entries(string $root, string $relative = '', bool $showHidden = false): array
    {
        $directory = $this->resolve($root, $relative);

        if (! is_dir($directory)) {
            throw new RuntimeException('That path is not a directory.');
        }

        $names = scandir($directory);

        if ($names === false) {
            throw new RuntimeException('Could not read the directory.');
        }

        $entries = [];

        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            if (! $showHidden && str_starts_with($name, '.')) {
                continue;
            }

            $absolutePath = $directory.DIRECTORY_SEPARATOR.$name;
            $isDirectory = is_dir($absolutePath);
            $size = $isDirectory ? null : (int) (@filesize($absolutePath) ?: 0);
            $modifiedAt = @filemtime($absolutePath);
            $path = $this->join($relative, $name);

            $entries[] = [
                'name' => $name,
                'path' => $path,
                'is_directory' => $isDirectory,
                'is_link' => is_link($absolutePath),
                'link_target' => is_link($absolutePath) ? (@readlink($absolutePath) ?: null) : null,
                'size' => $size,
                'permissions' => $this->permissions($absolutePath),
                'owner' => $this->owner($absolutePath),
                'modified_at' => $modifiedAt === false ? '—' : date('Y-m-d H:i', $modifiedAt),
                'editable' => ! $isDirectory && $size !== null && $size <= self::MAX_EDITABLE_BYTES,
                'protected' => $this->isProtected($path) || $this->isTrashPath($absolutePath),
            ];
        }

        usort($entries, function (array $a, array $b): int {
            if ($a['is_directory'] !== $b['is_directory']) {
                return $a['is_directory'] ? -1 : 1;
            }

            return strcasecmp($a['name'], $b['name']);
        });

        return $entries;
    }

    /**
     * Recursively sums file sizes under a directory without following symlinks.
     */
    public function directorySize(string $root, string $relative): int
    {
        $directory = $this->resolve($root, $relative);

        if (! is_dir($directory)) {
            throw new RuntimeException('That path is not a directory.');
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD,
        );

        $size = 0;

        foreach ($iterator as $file) {
            if ($file->isLink() || ! $file->isFile()) {
                continue;
            }

            $size += (int) (@filesize($file->getPathname()) ?: 0);
        }

        return $size;
    }

    public function read(string $root, string $relative): string
    {
        $this->assertEditable($relative);

        $file = $this->resolve($root, $relative);

        if (! is_file($file)) {
            throw new RuntimeException('That path is not a file.');
        }

        $size = (int) (@filesize($file) ?: 0);

        if ($size > self::MAX_EDITABLE_BYTES) {
            throw new RuntimeException('This file is too large to edit (maximum 2 MB). Download it instead.');
        }

        $contents = @file_get_contents($file);

        if ($contents === false) {
            throw new RuntimeException('Could not read the file.');
        }

        if (str_contains(substr($contents, 0, 8000), "\0")) {
            throw new RuntimeException('Binary files cannot be edited in the browser.');
        }

        if (function_exists('mb_check_encoding') && ! mb_check_encoding($contents, 'UTF-8')) {
            throw new RuntimeException('The file is not valid UTF-8 text.');
        }

        return $contents;
    }

    public function write(string $root, string $relative, string $contents): void
    {
        $this->assertEditable($relative);

        if (strlen($contents) > self::MAX_WRITE_BYTES) {
            throw new RuntimeException('The file is larger than the 5 MB save limit.');
        }

        $file = $this->resolve($root, $relative, mustExist: false);

        if (is_dir($file)) {
            throw new RuntimeException('A directory already exists with that name.');
        }

        if (@file_put_contents($file, $contents, LOCK_EX) === false) {
            throw new RuntimeException('Could not write the file. Check its permissions.');
        }
    }

    public function createFile(string $root, string $relative): void
    {
        $this->assertEditable($relative);

        $file = $this->resolve($root, $relative, mustExist: false);

        if (file_exists($file) || is_link($file)) {
            throw new RuntimeException('A file or folder with that name already exists.');
        }

        if (@file_put_contents($file, '', LOCK_EX) === false) {
            throw new RuntimeException('Could not create the file. Check the folder permissions.');
        }
    }

    public function createDirectory(string $root, string $relative): void
    {
        $this->assertEditable($relative);

        $directory = $this->resolve($root, $relative, mustExist: false);

        if (file_exists($directory) || is_link($directory)) {
            throw new RuntimeException('A file or folder with that name already exists.');
        }

        if (! @mkdir($directory, 0755)) {
            throw new RuntimeException('Could not create the folder. Check the parent permissions.');
        }
    }

    /**
     * Copies an uploaded file into a directory inside the root.
     */
    public function upload(string $root, string $directory, UploadedFile $file): string
    {
        $name = $this->validateName($file->getClientOriginalName());
        $relative = $this->join($directory, $name);

        $this->assertEditable($relative);

        $target = $this->resolve($root, $relative, mustExist: false);

        if (file_exists($target) || is_link($target)) {
            throw new RuntimeException($name.' already exists in this folder.');
        }

        $source = $file->getRealPath();

        if ($source === false || ! is_file($source)) {
            throw new RuntimeException('The upload did not arrive intact. Try again.');
        }

        if (! @copy($source, $target)) {
            throw new RuntimeException('Could not save '.$name.'. Check the folder permissions.');
        }

        return $relative;
    }

    /**
     * Renames an item inside its current directory and returns the new relative path.
     */
    public function rename(string $root, string $relative, string $newName): string
    {
        $relative = $this->normalizeRelative($relative);

        if ($relative === '') {
            throw new RuntimeException('The root directory cannot be renamed.');
        }

        $this->assertEditable($relative);

        $name = $this->validateName($newName);
        $source = $this->resolve($root, $relative);
        $targetRelative = $this->join($this->parentDirectory($relative), $name);
        $target = $this->resolve($root, $targetRelative, mustExist: false);

        if ($source === $target) {
            return $targetRelative;
        }

        $this->assertEditable($targetRelative);

        if (file_exists($target) || is_link($target)) {
            throw new RuntimeException('A file or folder with that name already exists.');
        }

        if (! @rename($source, $target)) {
            throw new RuntimeException('Could not rename the item. Check its permissions.');
        }

        return $targetRelative;
    }

    public function delete(string $root, string $relative): void
    {
        $relative = $this->normalizeRelative($relative);

        if ($relative === '') {
            throw new RuntimeException('The root directory cannot be deleted.');
        }

        $this->assertEditable($relative);

        $path = $this->resolve($root, $relative);

        if (is_link($path) || is_file($path)) {
            if (! @unlink($path)) {
                throw new RuntimeException('Could not delete the item. Check its permissions.');
            }

            return;
        }

        $this->deleteDirectory($path);
    }

    /**
     * Copies a file or folder into a directory inside the root.
     *
     * @return string The relative path of the copy.
     */
    public function copy(string $root, string $source, string $destinationDirectory): string
    {
        $root = $this->normalizeRoot($root);
        $source = $this->normalizeRelative($source);
        $destinationDirectory = $this->normalizeRelative($destinationDirectory);

        if ($source === '') {
            throw new RuntimeException('The root directory cannot be copied.');
        }

        $this->assertEditable($source);

        $sourcePath = $this->resolve($root, $source);
        $destinationPath = $this->resolve($root, $destinationDirectory);

        if (! is_dir($destinationPath)) {
            throw new RuntimeException('The destination is not a folder.');
        }

        if (is_link($sourcePath)) {
            throw new RuntimeException('Symlinks cannot be copied.');
        }

        if (is_dir($sourcePath) && $this->isWithin($destinationPath, $sourcePath)) {
            throw new RuntimeException('A folder cannot be copied into itself.');
        }

        $name = basename($source);
        $target = $this->uniqueCopyTarget($destinationPath, $name, is_dir($sourcePath));
        $targetRelative = $this->join($destinationDirectory, basename($target));

        $this->assertEditable($targetRelative);

        if (! $this->copyAbsolute($sourcePath, $target)) {
            throw new RuntimeException('Could not copy '.$source.'. Check the permissions.');
        }

        return $targetRelative;
    }

    /**
     * Moves a file or folder into a directory inside the root.
     */
    public function move(string $root, string $source, string $destinationDirectory): string
    {
        $root = $this->normalizeRoot($root);
        $source = $this->normalizeRelative($source);
        $destinationDirectory = $this->normalizeRelative($destinationDirectory);

        if ($source === '') {
            throw new RuntimeException('The root directory cannot be moved.');
        }

        $this->assertEditable($source);

        $sourcePath = $this->resolve($root, $source);
        $destinationPath = $this->resolve($root, $destinationDirectory);

        if (! is_dir($destinationPath)) {
            throw new RuntimeException('The destination is not a folder.');
        }

        if (is_link($sourcePath)) {
            throw new RuntimeException('Symlinks cannot be moved.');
        }

        if (is_dir($sourcePath) && $this->isWithin($destinationPath, $sourcePath)) {
            throw new RuntimeException('A folder cannot be moved into itself.');
        }

        if (dirname($sourcePath) === $destinationPath) {
            throw new RuntimeException(basename($source).' is already in that folder.');
        }

        $target = $destinationPath.DIRECTORY_SEPARATOR.basename($source);
        $targetRelative = $this->join($destinationDirectory, basename($source));

        $this->assertEditable($targetRelative);

        if (file_exists($target) || is_link($target)) {
            throw new RuntimeException(basename($source).' already exists in the destination.');
        }

        if (! $this->moveAbsolute($sourcePath, $target)) {
            throw new RuntimeException('Could not move '.$source.'. Check the permissions.');
        }

        return $targetRelative;
    }

    /**
     * Moves an item into the trash directory and records how to restore it.
     */
    public function trash(string $root, string $relative): string
    {
        $root = $this->normalizeRoot($root);
        $relative = $this->normalizeRelative($relative);

        if ($relative === '') {
            throw new RuntimeException('The root directory cannot be deleted.');
        }

        $this->assertEditable($relative);

        $source = $this->resolve($root, $relative);
        $id = now()->format('Ymd-His').'-'.bin2hex(random_bytes(4));
        $payload = $this->trashPath().'/payloads/'.$id;

        $this->ensureDirectory(dirname($payload));

        if (! $this->moveAbsolute($source, $payload)) {
            throw new RuntimeException('Could not move the item to the trash. Check its permissions.');
        }

        $meta = [
            'id' => $id,
            'root' => $root,
            'path' => $relative,
            'is_directory' => is_dir($payload),
            'deleted_at' => now()->toIso8601String(),
        ];

        $this->ensureDirectory($this->trashPath().'/meta');

        if (@file_put_contents(
            $this->trashPath().'/meta/'.$id.'.json',
            json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            LOCK_EX,
        ) === false) {
            throw new RuntimeException('The item moved to the trash, but its restore record could not be written.');
        }

        return $id;
    }

    /**
     * @return list<array{id: string, root: string, path: string, name: string, is_directory: bool, deleted_at: string, size: int|null}>
     */
    public function trashItems(): array
    {
        $metaDirectory = $this->trashPath().'/meta';

        if (! is_dir($metaDirectory)) {
            return [];
        }

        $items = [];
        $files = glob($metaDirectory.'/*.json') ?: [];

        foreach ($files as $file) {
            $meta = json_decode((string) @file_get_contents($file), true);

            if (! is_array($meta) || ! isset($meta['id'], $meta['root'], $meta['path'], $meta['deleted_at'])) {
                continue;
            }

            if (array_key_exists($meta['root'], $this->roots()) === false) {
                continue;
            }

            $payload = $this->trashPath().'/payloads/'.$meta['id'];

            $items[] = [
                'id' => (string) $meta['id'],
                'root' => (string) $meta['root'],
                'path' => (string) $meta['path'],
                'name' => basename((string) $meta['path']),
                'is_directory' => (bool) ($meta['is_directory'] ?? false),
                'deleted_at' => (string) $meta['deleted_at'],
                'size' => is_file($payload) ? (int) (@filesize($payload) ?: 0) : null,
            ];
        }

        usort($items, fn (array $a, array $b): int => strcmp($b['deleted_at'], $a['deleted_at']));

        return $items;
    }

    public function restore(string $id): string
    {
        $meta = $this->readTrashMeta($id);
        $targetRelative = $this->normalizeRelative((string) $meta['path']);
        $root = $this->normalizeRoot((string) $meta['root']);
        $payload = $this->trashPath().'/payloads/'.$id;

        if (! file_exists($payload) && ! is_link($payload)) {
            throw new RuntimeException('The trashed item is missing from disk.');
        }

        if ($targetRelative === '') {
            throw new RuntimeException('The restore record is invalid.');
        }

        $this->assertEditable($targetRelative);

        $target = $this->resolve($root, $targetRelative, mustExist: false);
        $this->ensureDirectory(dirname($target));

        if (file_exists($target) || is_link($target)) {
            throw new RuntimeException('Something already exists at '.$targetRelative.'. Rename or remove it first.');
        }

        if (! $this->moveAbsolute($payload, $target)) {
            throw new RuntimeException('Could not restore the item. Check the folder permissions.');
        }

        @unlink($this->trashPath().'/meta/'.$id.'.json');

        return $targetRelative;
    }

    public function deleteForever(string $id): void
    {
        $this->readTrashMeta($id);

        $payload = $this->trashPath().'/payloads/'.$id;

        if (file_exists($payload) || is_link($payload)) {
            $this->deleteAbsolute($payload);

            if (file_exists($payload) || is_link($payload)) {
                throw new RuntimeException('Could not delete the trashed item. Check its permissions.');
            }
        }

        @unlink($this->trashPath().'/meta/'.$id.'.json');
    }

    public function emptyTrash(): int
    {
        $items = $this->trashItems();

        foreach ($items as $item) {
            $this->deleteForever($item['id']);
        }

        return count($items);
    }

    /**
     * Builds a zip archive of the given paths and returns its absolute path.
     *
     * @param  list<string>  $paths
     */
    public function archive(string $root, array $paths): string
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('The PHP zip extension is not installed on this server.');
        }

        if ($paths === []) {
            throw new RuntimeException('Select at least one item to zip.');
        }

        $root = $this->normalizeRoot($root);
        $archivePath = $this->ensureDirectory($this->trashPath().'/archives').'/file-manager-'.bin2hex(random_bytes(6)).'.zip';

        $zip = new ZipArchive;

        if ($zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the zip archive.');
        }

        try {
            foreach ($paths as $path) {
                $relative = $this->normalizeRelative((string) $path);

                if ($relative === '') {
                    throw new RuntimeException('The root directory cannot be zipped.');
                }

                $absolute = $this->resolve($root, $relative);

                if (is_dir($absolute) && ! is_link($absolute)) {
                    $this->addDirectoryToZip($zip, $absolute, $relative);
                } else {
                    if (! $zip->addFile($absolute, $relative)) {
                        throw new RuntimeException('Could not add '.$relative.' to the archive.');
                    }
                }
            }

            if ($zip->numFiles === 0) {
                throw new RuntimeException('Nothing to zip.');
            }
        } catch (Throwable $exception) {
            $zip->close();
            @unlink($archivePath);

            throw $exception;
        }

        $zip->close();

        if (! is_file($archivePath) || filesize($archivePath) > self::MAX_ARCHIVE_BYTES) {
            @unlink($archivePath);

            throw new RuntimeException('The zip archive failed or is too large.');
        }

        return $archivePath;
    }

    /**
     * Extracts a .zip file into its own directory. Protected entries (.env, vendor, …)
     * are skipped so a site backup cannot overwrite secrets or dependencies.
     *
     * @return array{extracted: int, skipped: int}
     */
    public function extract(string $root, string $relative, bool $overwrite = false): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('The PHP zip extension is not installed on this server.');
        }

        $relative = $this->normalizeRelative($relative);
        $this->assertEditable($relative);

        if (strtolower(pathinfo($relative, PATHINFO_EXTENSION)) !== 'zip') {
            throw new RuntimeException('Only .zip files can be extracted.');
        }

        $archivePath = $this->resolve($root, $relative);
        $destination = $this->resolve($root, $this->parentDirectory($relative));

        $zip = new ZipArchive;
        $opened = $zip->open($archivePath);

        if ($opened !== true) {
            throw new RuntimeException('Could not open the zip file.');
        }

        $extracted = 0;
        $skipped = 0;

        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entryName = (string) $zip->getNameIndex($index);

                if ($entryName === '') {
                    continue;
                }

                if (! $this->isSafeArchiveEntry($entryName)) {
                    throw new RuntimeException('The archive contains an unsafe path: '.$entryName);
                }

                $entryRelative = $this->join($this->parentDirectory($relative), $entryName);

                if ($this->isProtected($entryRelative)) {
                    $skipped++;

                    continue;
                }

                $entryAbsolute = $destination.DIRECTORY_SEPARATOR.$entryName;

                if (str_ends_with($entryName, '/')) {
                    $this->ensureDirectory(rtrim($entryAbsolute, DIRECTORY_SEPARATOR));

                    continue;
                }

                $this->ensureDirectory(dirname($entryAbsolute));

                $stream = $zip->getStream($entryName);

                if ($stream === false) {
                    throw new RuntimeException('Could not read '.$entryName.' from the archive.');
                }

                if ((file_exists($entryAbsolute) || is_link($entryAbsolute)) && ! $overwrite) {
                    fclose($stream);

                    throw new RuntimeException($entryName.' already exists. Tick overwrite to replace it.');
                }

                $target = @fopen($entryAbsolute, 'wb');

                if ($target === false) {
                    fclose($stream);

                    throw new RuntimeException('Could not write '.$entryName.'. Check the folder permissions.');
                }

                $written = stream_copy_to_stream($stream, $target);

                fclose($target);
                fclose($stream);

                if ($written === false) {
                    throw new RuntimeException('Could not write '.$entryName.'. Check the folder permissions.');
                }

                $extracted++;
            }
        } finally {
            $zip->close();
        }

        return ['extracted' => $extracted, 'skipped' => $skipped];
    }

    public function resolve(string $root, string $relative = '', bool $mustExist = true): string
    {
        $root = $this->normalizeRoot($root);
        $relative = $this->normalizeRelative($relative);
        $candidate = $relative === ''
            ? $root
            : $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);

        if ($this->isTrashPath($candidate)) {
            throw new RuntimeException('That folder is the file manager trash. Use the Trash section to restore or empty it.');
        }

        $realPath = realpath($candidate);

        if ($realPath === false) {
            if ($mustExist) {
                throw new RuntimeException('That file or folder no longer exists.');
            }

            $parent = realpath(dirname($candidate));

            if ($parent === false || ! $this->isWithin($parent, $root)) {
                throw new RuntimeException('That path is outside the allowed directory.');
            }

            return $candidate;
        }

        if (! $this->isWithin($realPath, $root)) {
            throw new RuntimeException('That path is outside the allowed directory.');
        }

        return $realPath;
    }

    public function isProtected(string $relative): bool
    {
        $relative = $this->normalizeRelative($relative);

        if ($relative === '') {
            return false;
        }

        $patterns = $this->protected ?? config('panel.file_manager_protected', []);
        $segments = explode('/', $relative);

        foreach ((array) $patterns as $pattern) {
            $pattern = trim((string) $pattern);

            if ($pattern === '') {
                continue;
            }

            if (str_contains($pattern, '/')) {
                if (Str::is($pattern, $relative) || Str::is('*/'.$pattern, $relative)) {
                    return true;
                }

                continue;
            }

            foreach ($segments as $segment) {
                if (Str::is($pattern, $segment)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function isEditable(string $relative): bool
    {
        return ! $this->isProtected($relative);
    }

    public static function humanSize(int|float|null $bytes): string
    {
        if ($bytes === null) {
            return '—';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $size = (float) $bytes;
        $unit = 0;

        while ($size >= 1024 && $unit < count($units) - 1) {
            $size /= 1024;
            $unit++;
        }

        return $unit === 0
            ? number_format($size).' '.$units[$unit]
            : number_format($size, 1).' '.$units[$unit];
    }

    public function join(string $directory, string $name): string
    {
        $directory = $this->normalizeRelative($directory);

        return $directory === '' ? $name : $directory.'/'.$name;
    }

    public function parentDirectory(string $relative): string
    {
        $relative = $this->normalizeRelative($relative);

        if (! str_contains($relative, '/')) {
            return '';
        }

        return substr($relative, 0, (int) strrpos($relative, '/'));
    }

    public function trashPath(): string
    {
        return rtrim($this->trashPath ?? (string) config('panel.file_manager_trash_path', storage_path('app/file-trash')), DIRECTORY_SEPARATOR);
    }

    private function assertEditable(string $relative): void
    {
        if ($this->isProtected($relative)) {
            throw new RuntimeException('That file is protected by the panel. Change FILE_MANAGER_PROTECTED on the server to allow it.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readTrashMeta(string $id): array
    {
        if (preg_match('/^[A-Za-z0-9-]+$/', $id) !== 1) {
            throw new RuntimeException('Unknown trash item.');
        }

        $file = $this->trashPath().'/meta/'.$id.'.json';

        if (! is_file($file)) {
            throw new RuntimeException('Unknown trash item.');
        }

        $meta = json_decode((string) @file_get_contents($file), true);

        if (! is_array($meta) || ! isset($meta['root'], $meta['path'])) {
            throw new RuntimeException('The trash record is damaged.');
        }

        $meta['id'] = $id;

        return $meta;
    }

    private function addDirectoryToZip(ZipArchive $zip, string $directory, string $prefix): void
    {
        $names = scandir($directory);

        if ($names === false) {
            throw new RuntimeException('Could not read the folder.');
        }

        if ($names === ['.', '..'] || count($names) === 2) {
            $zip->addEmptyDir($prefix);

            return;
        }

        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $path = $directory.DIRECTORY_SEPARATOR.$name;
            $relative = $prefix.'/'.$name;

            if (is_dir($path) && ! is_link($path)) {
                $this->addDirectoryToZip($zip, $path, $relative);
            } elseif (! $zip->addFile($path, $relative)) {
                throw new RuntimeException('Could not add '.$relative.' to the archive.');
            }
        }
    }

    private function isSafeArchiveEntry(string $entryName): bool
    {
        if (str_contains($entryName, "\0")) {
            return false;
        }

        $normalized = str_replace('\\', '/', $entryName);

        if (str_starts_with($normalized, '/') || preg_match('/^[A-Za-z]:/', $normalized) === 1) {
            return false;
        }

        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '..') {
                return false;
            }
        }

        return true;
    }

    private function normalizeRoot(string $root): string
    {
        $realPath = realpath($root);

        if ($realPath === false || ! in_array($realPath, $this->roots(), true)) {
            throw new RuntimeException('That root directory is not available.');
        }

        return $realPath;
    }

    private function normalizeRelative(string $relative): string
    {
        if (str_contains($relative, "\0")) {
            throw new RuntimeException('Invalid path.');
        }

        $segments = explode('/', trim(str_replace('\\', '/', $relative), '/'));

        $clean = [];

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                throw new RuntimeException('That path is outside the allowed directory.');
            }

            $clean[] = $segment;
        }

        return implode('/', $clean);
    }

    private function validateName(string $name): string
    {
        if ($name === '' || trim($name) === '') {
            throw new RuntimeException('Enter a name.');
        }

        if (str_contains($name, "\0") || str_contains($name, '/') || str_contains($name, '\\')) {
            throw new RuntimeException('The name cannot contain slashes.');
        }

        if ($name === '.' || $name === '..') {
            throw new RuntimeException('That name is not allowed.');
        }

        if (strlen($name) > 255) {
            throw new RuntimeException('The name is too long (maximum 255 characters).');
        }

        return $name;
    }

    private function deleteDirectory(string $directory): void
    {
        $names = scandir($directory);

        if ($names === false) {
            throw new RuntimeException('Could not read the folder.');
        }

        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $path = $directory.DIRECTORY_SEPARATOR.$name;

            if (is_link($path) || is_file($path)) {
                if (! @unlink($path)) {
                    throw new RuntimeException('Could not delete '.$name.'. Check its permissions.');
                }

                continue;
            }

            $this->deleteDirectory($path);
        }

        if (! @rmdir($directory)) {
            throw new RuntimeException('Could not delete the folder. Check its permissions.');
        }
    }

    private function uniqueCopyTarget(string $directory, string $name, bool $isDirectory): string
    {
        $target = $directory.DIRECTORY_SEPARATOR.$name;

        if (! file_exists($target) && ! is_link($target)) {
            return $target;
        }

        $extension = $isDirectory ? '' : (string) pathinfo($name, PATHINFO_EXTENSION);
        $base = $isDirectory ? $name : pathinfo($name, PATHINFO_FILENAME);
        $suffix = $isDirectory ? ' copy' : ' (copy)';

        for ($attempt = 1; $attempt <= 100; $attempt++) {
            $candidateName = $base.$suffix.($attempt > 1 ? ' '.$attempt : '').($extension !== '' ? '.'.$extension : '');
            $candidate = $directory.DIRECTORY_SEPARATOR.$candidateName;

            if (! file_exists($candidate) && ! is_link($candidate)) {
                return $candidate;
            }
        }

        throw new RuntimeException('Could not find a free name for the copy.');
    }

    private function copyAbsolute(string $source, string $target): bool
    {
        if (is_file($source)) {
            return @copy($source, $target);
        }

        if (! is_dir($source)) {
            return false;
        }

        if (! @mkdir($target, 0755) && ! is_dir($target)) {
            return false;
        }

        foreach (scandir($source) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            if (! $this->copyAbsolute($source.DIRECTORY_SEPARATOR.$name, $target.DIRECTORY_SEPARATOR.$name)) {
                return false;
            }
        }

        return true;
    }

    private function deleteAbsolute(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }

        $this->deleteDirectory($path);
    }

    /**
     * Moves a file or folder, falling back to copy + delete across filesystems.
     */
    private function moveAbsolute(string $source, string $target): bool
    {
        if (@rename($source, $target)) {
            return true;
        }

        if (is_file($source) || is_link($source)) {
            if (! @copy($source, $target)) {
                return false;
            }

            return @unlink($source);
        }

        if (! is_dir($source)) {
            return false;
        }

        $this->ensureDirectory($target);

        foreach (scandir($source) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            if (! $this->moveAbsolute($source.DIRECTORY_SEPARATOR.$name, $target.DIRECTORY_SEPARATOR.$name)) {
                return false;
            }
        }

        return @rmdir($source);
    }

    private function ensureDirectory(string $directory): string
    {
        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException('Could not create the folder '.$directory.' on the server.');
        }

        return $directory;
    }

    private function permissions(string $path): string
    {
        $perms = @fileperms($path);

        if ($perms === false) {
            return '—';
        }

        return substr(sprintf('%o', $perms), -4);
    }

    private function owner(string $path): string
    {
        $uid = @fileowner($path);
        $gid = @filegroup($path);

        if (! is_int($uid) || ! is_int($gid)) {
            return '—';
        }

        $user = function_exists('posix_getpwuid') ? (posix_getpwuid($uid)['name'] ?? (string) $uid) : (string) $uid;
        $group = function_exists('posix_getgrgid') ? (posix_getgrgid($gid)['name'] ?? (string) $gid) : (string) $gid;

        return $user.':'.$group;
    }

    private function isTrashPath(string $path): bool
    {
        $trash = $this->trashPath();

        if ($trash === '' || $trash === DIRECTORY_SEPARATOR) {
            return false;
        }

        $path = rtrim($path, DIRECTORY_SEPARATOR);

        return $path === $trash || str_starts_with($path, $trash.DIRECTORY_SEPARATOR);
    }

    private function isWithin(string $path, string $root): bool
    {
        return $path === $root
            || str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR);
    }
}
