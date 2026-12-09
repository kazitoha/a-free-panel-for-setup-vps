<?php

namespace App\Services;

use RuntimeException;

class FileManager
{
    public const MAX_EDITABLE_BYTES = 2 * 1024 * 1024;

    public const MAX_WRITE_BYTES = 5 * 1024 * 1024;

    /**
     * @param  list<string>|null  $roots
     */
    public function __construct(private ?array $roots = null) {}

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
     * @return list<array{name: string, path: string, is_directory: bool, is_link: bool, size: int|null, modified_at: string, editable: bool}>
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

            $entries[] = [
                'name' => $name,
                'path' => $this->join($relative, $name),
                'is_directory' => $isDirectory,
                'is_link' => is_link($absolutePath),
                'size' => $size,
                'modified_at' => $modifiedAt === false ? '—' : date('Y-m-d H:i', $modifiedAt),
                'editable' => ! $isDirectory && $size !== null && $size <= self::MAX_EDITABLE_BYTES,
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

    public function read(string $root, string $relative): string
    {
        $file = $this->resolve($root, $relative);

        if (! is_file($file)) {
            throw new RuntimeException('That path is not a file.');
        }

        $size = (int) (filesize($file) ?: 0);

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
        $directory = $this->resolve($root, $relative, mustExist: false);

        if (file_exists($directory) || is_link($directory)) {
            throw new RuntimeException('A file or folder with that name already exists.');
        }

        if (! @mkdir($directory, 0755)) {
            throw new RuntimeException('Could not create the folder. Check the parent permissions.');
        }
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

        $name = $this->validateName($newName);
        $source = $this->resolve($root, $relative);
        $targetRelative = $this->join($this->parentDirectory($relative), $name);
        $target = $this->resolve($root, $targetRelative, mustExist: false);

        if ($source === $target) {
            return $targetRelative;
        }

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

        $path = $this->resolve($root, $relative);

        if (is_link($path) || is_file($path)) {
            if (! @unlink($path)) {
                throw new RuntimeException('Could not delete the item. Check its permissions.');
            }

            return;
        }

        $this->deleteDirectory($path);
    }

    public function resolve(string $root, string $relative = '', bool $mustExist = true): string
    {
        $root = $this->normalizeRoot($root);
        $relative = $this->normalizeRelative($relative);
        $candidate = $relative === ''
            ? $root
            : $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);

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

    private function isWithin(string $path, string $root): bool
    {
        return $path === $root
            || str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR);
    }
}
