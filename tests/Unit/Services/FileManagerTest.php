<?php

namespace Tests\Unit\Services;

use App\Services\FileManager;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

class FileManagerTest extends TestCase
{
    private string $root;

    private FileManager $files;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/panel-file-manager-'.bin2hex(random_bytes(6));
        mkdir($this->root, 0755, true);

        $this->files = new FileManager([$this->root]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    public function test_it_creates_edits_renames_and_deletes_files_and_folders(): void
    {
        $this->files->createDirectory($this->root, 'docs');
        $this->files->createFile($this->root, 'docs/readme.txt');
        $this->files->write($this->root, 'docs/readme.txt', 'hello');

        $this->assertSame('hello', $this->files->read($this->root, 'docs/readme.txt'));

        $newPath = $this->files->rename($this->root, 'docs/readme.txt', 'guide.txt');

        $this->assertSame('docs/guide.txt', $newPath);
        $this->assertFileExists($this->root.'/docs/guide.txt');
        $this->assertFileDoesNotExist($this->root.'/docs/readme.txt');

        $this->files->delete($this->root, 'docs');

        $this->assertDirectoryDoesNotExist($this->root.'/docs');
    }

    public function test_it_lists_directories_before_files_and_hides_dotfiles_by_default(): void
    {
        mkdir($this->root.'/z-folder');
        file_put_contents($this->root.'/a-file.txt', 'a');
        file_put_contents($this->root.'/.env', 'secret');

        $entries = $this->files->entries($this->root);

        $this->assertSame('z-folder', $entries[0]['name']);
        $this->assertSame('a-file.txt', $entries[1]['name']);
        $this->assertCount(2, $entries);

        $this->assertCount(3, $this->files->entries($this->root, showHidden: true));
    }

    public function test_it_rejects_path_traversal(): void
    {
        file_put_contents($this->root.'/inside.txt', 'inside');

        $this->expectException(RuntimeException::class);

        $this->files->read($this->root, '../outside.txt');
    }

    public function test_it_rejects_symlinks_that_point_outside_the_root(): void
    {
        $outside = sys_get_temp_dir().'/panel-file-manager-outside-'.bin2hex(random_bytes(6));
        mkdir($outside, 0755, true);
        file_put_contents($outside.'/secret.txt', 'secret');

        if (! @symlink($outside, $this->root.'/escape')) {
            File::deleteDirectory($outside);
            $this->markTestSkipped('Symlinks are not available.');
        }

        try {
            $this->expectException(RuntimeException::class);
            $this->files->read($this->root, 'escape/secret.txt');
        } finally {
            File::deleteDirectory($outside);
        }
    }

    public function test_it_refuses_to_edit_binary_files(): void
    {
        file_put_contents($this->root.'/image.bin', "\x00\x01\x02binary");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Binary files cannot be edited');

        $this->files->read($this->root, 'image.bin');
    }

    public function test_it_refuses_to_delete_the_root_directory(): void
    {
        $this->expectException(RuntimeException::class);

        $this->files->delete($this->root, '');
    }
}
