<?php

namespace Tests\Unit\Services;

use App\Services\Files\FileManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

class FileManagerTest extends TestCase
{
    private string $root;

    private string $trash;

    private FileManager $files;

    protected function setUp(): void
    {
        parent::setUp();

        $base = sys_get_temp_dir().'/panel-file-manager-'.bin2hex(random_bytes(6));
        $this->root = $base.'/root';
        $this->trash = $base.'/trash';

        mkdir($this->root, 0755, true);

        $this->files = new FileManager(
            [$this->root],
            ['.env', '.env.*', 'vendor', 'vendor/*'],
            $this->trash,
        );
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname($this->root));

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

    public function test_entries_include_unix_permissions(): void
    {
        file_put_contents($this->root.'/script.sh', 'echo hi');
        chmod($this->root.'/script.sh', 0640);

        $entry = collect($this->files->entries($this->root))->firstWhere('name', 'script.sh');

        $this->assertSame('0640', $entry['permissions']);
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

        $this->files->trash($this->root, '');
    }

    public function test_protected_paths_cannot_be_edited_renamed_or_deleted(): void
    {
        file_put_contents($this->root.'/.env', 'APP_KEY=secret');
        mkdir($this->root.'/vendor');
        file_put_contents($this->root.'/vendor/autoload.php', '<?php');

        $entries = collect($this->files->entries($this->root, showHidden: true))
            ->keyBy('name');

        $this->assertTrue($entries['.env']['protected']);
        $this->assertTrue($entries['vendor']['protected']);
        $this->assertTrue($this->files->isProtected('nested/vendor/autoload.php'));

        foreach ([
            fn () => $this->files->read($this->root, '.env'),
            fn () => $this->files->write($this->root, '.env', 'hacked'),
            fn () => $this->files->rename($this->root, '.env', 'app.env'),
            fn () => $this->files->trash($this->root, '.env'),
            fn () => $this->files->trash($this->root, 'vendor'),
        ] as $operation) {
            try {
                $operation();
                $this->fail('A protected path operation was allowed.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('protected', $exception->getMessage());
            }
        }

        $this->assertSame('APP_KEY=secret', file_get_contents($this->root.'/.env'));
    }

    public function test_deleting_moves_items_to_the_trash_and_they_can_be_restored(): void
    {
        $this->files->createDirectory($this->root, 'reports');
        file_put_contents($this->root.'/reports/january.txt', 'jan');
        file_put_contents($this->root.'/loose.txt', 'loose');

        $this->files->trash($this->root, 'reports');
        $this->files->trash($this->root, 'loose.txt');

        $this->assertDirectoryDoesNotExist($this->root.'/reports');
        $this->assertFileDoesNotExist($this->root.'/loose.txt');

        $items = collect($this->files->trashItems())->keyBy('path');

        $this->assertCount(2, $items);
        $this->assertTrue($items['reports']['is_directory']);
        $this->assertSame(5, $items['loose.txt']['size']);

        $this->files->restore($items['reports']['id']);
        $this->files->restore($items['loose.txt']['id']);

        $this->assertSame('jan', file_get_contents($this->root.'/reports/january.txt'));
        $this->assertSame('loose', file_get_contents($this->root.'/loose.txt'));
        $this->assertSame([], $this->files->trashItems());
    }

    public function test_trash_items_can_be_deleted_forever_and_emptied(): void
    {
        file_put_contents($this->root.'/one.txt', '1');
        file_put_contents($this->root.'/two.txt', '2');

        $this->files->trash($this->root, 'one.txt');
        $this->files->trash($this->root, 'two.txt');

        $items = collect($this->files->trashItems())->keyBy('path');

        $this->files->deleteForever($items['one.txt']['id']);

        $this->assertCount(1, $this->files->trashItems());

        $this->assertSame(1, $this->files->emptyTrash());
        $this->assertSame([], $this->files->trashItems());
    }

    public function test_restoring_refuses_to_overwrite_an_existing_path(): void
    {
        file_put_contents($this->root.'/report.txt', 'old');
        $this->files->trash($this->root, 'report.txt');
        file_put_contents($this->root.'/report.txt', 'new');

        $id = $this->files->trashItems()[0]['id'];

        $this->expectException(RuntimeException::class);

        $this->files->restore($id);
    }

    public function test_it_zips_a_folder_and_extracts_it_back(): void
    {
        $this->files->createDirectory($this->root, 'site');
        file_put_contents($this->root.'/site/index.php', '<?php echo "hi";');
        mkdir($this->root.'/site/assets');
        file_put_contents($this->root.'/site/assets/app.css', 'body{}');

        $archive = $this->files->archive($this->root, ['site']);

        $this->assertFileExists($archive);

        $zip = new \ZipArchive;
        $zip->open($archive);
        $this->assertSame(2, $zip->numFiles);
        $zip->close();

        $this->files->delete($this->root, 'site');

        copy($archive, $this->root.'/site.zip');
        unlink($archive);

        $result = $this->files->extract($this->root, 'site.zip');

        $this->assertSame(2, $result['extracted']);
        $this->assertSame(0, $result['skipped']);
        $this->assertSame('<?php echo "hi";', file_get_contents($this->root.'/site/index.php'));
        $this->assertSame('body{}', file_get_contents($this->root.'/site/assets/app.css'));
    }

    public function test_extraction_skips_protected_entries_and_rejects_zip_slip(): void
    {
        $zipPath = $this->root.'/backup.zip';
        $zip = new \ZipArchive;
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('.env', 'SECRET=1');
        $zip->addFromString('index.php', '<?php');
        $zip->close();

        $result = $this->files->extract($this->root, 'backup.zip');

        $this->assertSame(1, $result['extracted']);
        $this->assertSame(1, $result['skipped']);
        $this->assertFileDoesNotExist($this->root.'/.env');
        $this->assertFileExists($this->root.'/index.php');

        $evil = $this->root.'/evil.zip';
        $zip = new \ZipArchive;
        $zip->open($evil, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('../escaped.txt', 'nope');
        $zip->close();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unsafe path');

        $this->files->extract($this->root, 'evil.zip');
    }

    public function test_it_copies_files_and_folders_with_a_unique_name_in_the_same_folder(): void
    {
        $this->files->createDirectory($this->root, 'docs');
        file_put_contents($this->root.'/docs/a.txt', 'one');
        $this->files->createDirectory($this->root, 'backup');

        $this->assertSame('backup/docs', $this->files->copy($this->root, 'docs', 'backup'));
        $this->assertSame('one', file_get_contents($this->root.'/backup/docs/a.txt'));

        $this->assertSame('docs copy', $this->files->copy($this->root, 'docs', ''));
        $this->assertSame('docs copy 2', $this->files->copy($this->root, 'docs', ''));
        $this->assertFileExists($this->root.'/docs copy/a.txt');

        file_put_contents($this->root.'/doc.txt', 'hello');
        $this->assertSame('doc (copy).txt', $this->files->copy($this->root, 'doc.txt', ''));
    }

    public function test_it_moves_items_between_folders_and_refuses_invalid_targets(): void
    {
        $this->files->createDirectory($this->root, 'source');
        $this->files->createDirectory($this->root, 'target');
        file_put_contents($this->root.'/source/notes.txt', 'move me');

        $this->assertSame('target/notes.txt', $this->files->move($this->root, 'source/notes.txt', 'target'));
        $this->assertFileExists($this->root.'/target/notes.txt');
        $this->assertFileDoesNotExist($this->root.'/source/notes.txt');

        foreach ([
            fn () => $this->files->move($this->root, 'target/notes.txt', 'target'),
            fn () => $this->files->move($this->root, 'target', 'target'),
            fn () => $this->files->move($this->root, 'target', ''),
            fn () => $this->files->copy($this->root, 'target', 'target'),
        ] as $operation) {
            try {
                $operation();
                $this->fail('The invalid transfer should have been rejected.');
            } catch (RuntimeException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }

        $this->assertFileExists($this->root.'/target/notes.txt');
    }

    public function test_protected_paths_cannot_be_copied(): void
    {
        file_put_contents($this->root.'/.env', 'SECRET=1');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('protected');

        $this->files->copy($this->root, '.env', '');
    }

    public function test_it_uploads_a_file_into_the_current_folder(): void
    {
        $this->files->createDirectory($this->root, 'uploads');

        $file = UploadedFile::fake()->createWithContent('notes.txt', 'uploaded body');

        $relative = $this->files->upload($this->root, 'uploads', $file);

        $this->assertSame('uploads/notes.txt', $relative);
        $this->assertSame('uploaded body', file_get_contents($this->root.'/uploads/notes.txt'));
    }

    public function test_it_calculates_directory_size_recursively_without_following_symlinks(): void
    {
        mkdir($this->root.'/site/nested', 0755, true);
        mkdir($this->root.'/other', 0755, true);
        file_put_contents($this->root.'/site/index.php', str_repeat('a', 100));
        file_put_contents($this->root.'/site/nested/readme.txt', str_repeat('b', 50));
        file_put_contents($this->root.'/other/extra.bin', str_repeat('c', 500));

        if (! @symlink($this->root.'/other', $this->root.'/site/linked')) {
            $this->markTestSkipped('Symlinks are not available.');
        }

        $this->assertSame(150, $this->files->directorySize($this->root, 'site'));
    }

    public function test_it_rejects_directory_size_for_a_file(): void
    {
        file_put_contents($this->root.'/note.txt', 'hi');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not a directory');

        $this->files->directorySize($this->root, 'note.txt');
    }

    public function test_it_refuses_to_upload_duplicates_or_protected_names(): void
    {
        file_put_contents($this->root.'/taken.txt', 'x');

        $duplicate = UploadedFile::fake()->createWithContent('taken.txt', 'x');
        $protected = UploadedFile::fake()->createWithContent('.env', 'SECRET=1');

        foreach ([[$duplicate, 'already exists'], [$protected, 'protected']] as [$file, $message]) {
            try {
                $this->files->upload($this->root, '', $file);
                $this->fail('The upload should have been rejected.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString($message, $exception->getMessage());
            }
        }

        $this->assertFileDoesNotExist($this->root.'/.env');
        $this->assertSame('x', file_get_contents($this->root.'/taken.txt'));
    }
}
