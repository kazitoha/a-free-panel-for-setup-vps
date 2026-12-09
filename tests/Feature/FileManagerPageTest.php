<?php

namespace Tests\Feature;

use App\Filament\Pages\FileManager;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

class FileManagerPageTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/panel-file-manager-page-'.bin2hex(random_bytes(6));
        $this->root = $this->base.'/root';
        mkdir($this->root, 0755, true);

        config([
            'panel.file_manager_roots' => [$this->root],
            'panel.file_manager_trash_path' => $this->base.'/trash',
            'panel.file_manager_protected' => ['.env', 'vendor', 'vendor/*'],
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);

        parent::tearDown();
    }

    public function test_file_manager_page_loads(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/admin/files')->assertOk();
    }

    public function test_it_creates_edits_renames_and_deletes_items_through_the_page(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $component = Livewire::test(FileManager::class)
            ->assertSet('root', $this->root);

        $component
            ->set('newName', 'docs')
            ->call('createFolder')
            ->assertHasNoErrors()
            ->assertSee('docs');

        $this->assertDirectoryExists($this->root.'/docs');

        $component
            ->set('newName', 'hello.txt')
            ->call('createFile')
            ->assertSet('editorOpen', true)
            ->assertSee('hello.txt')
            ->set('editorContents', 'hello world')
            ->call('saveFile')
            ->assertHasNoErrors()
            ->call('closeEditor');

        $this->assertFileExists($this->root.'/hello.txt');
        $this->assertSame('hello world', file_get_contents($this->root.'/hello.txt'));

        $component
            ->call('startRename', 'hello.txt')
            ->set('renameValue', 'greeting.txt')
            ->call('renameItem')
            ->assertHasNoErrors();

        $this->assertFileDoesNotExist($this->root.'/hello.txt');
        $this->assertFileExists($this->root.'/greeting.txt');

        $component->call('deleteItem', 'greeting.txt');

        $this->assertFileDoesNotExist($this->root.'/greeting.txt');
        $this->assertSame('greeting.txt', $component->get('trashItems')[0]['path']);
    }

    public function test_it_handles_names_with_apostrophes_through_row_actions(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $component = Livewire::test(FileManager::class)
            ->set('newName', "it's here")
            ->call('createFolder')
            ->assertHasNoErrors();

        $this->assertDirectoryExists($this->root."/it's here");

        $component
            ->set('newName', "note's.txt")
            ->call('createFile')
            ->assertSet('editorOpen', true)
            ->call('closeEditor');

        $index = collect($component->get('entries'))
            ->search(fn (array $entry): bool => $entry['name'] === "note's.txt");

        $this->assertIsInt($index);

        $component
            ->call('openEntry', $index)
            ->assertSet('editorOpen', true)
            ->assertSet('editorPath', "note's.txt")
            ->call('closeEditor')
            ->call('deleteEntry', $index)
            ->assertHasNoErrors();

        $this->assertFileDoesNotExist($this->root."/note's.txt");
    }

    public function test_it_uploads_multiple_files_and_can_restore_them_from_the_trash(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $component = Livewire::test(FileManager::class)
            ->set('uploads', [
                UploadedFile::fake()->createWithContent('one.txt', 'first'),
                UploadedFile::fake()->createWithContent('two.txt', 'second'),
            ])
            ->call('uploadFiles')
            ->assertHasNoErrors();

        $this->assertSame('first', file_get_contents($this->root.'/one.txt'));
        $this->assertSame('second', file_get_contents($this->root.'/two.txt'));
        $this->assertSame([], $component->get('uploads'));

        $component->call('deleteItem', 'one.txt');
        $this->assertFileDoesNotExist($this->root.'/one.txt');

        $id = $component->get('trashItems')[0]['id'];
        $component->call('restoreTrash', $id)->assertHasNoErrors();

        $this->assertSame('first', file_get_contents($this->root.'/one.txt'));
        $this->assertSame([], $component->get('trashItems'));
    }

    public function test_protected_files_are_flagged_and_cannot_be_deleted_from_the_page(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        file_put_contents($this->root.'/.env', 'SECRET=1');
        mkdir($this->root.'/vendor');

        $component = Livewire::test(FileManager::class)->set('showHidden', true);
        $entries = collect($component->get('entries'))->keyBy('name');

        $this->assertTrue($entries['.env']['protected']);
        $this->assertTrue($entries['vendor']['protected']);
        $this->assertStringNotContainsString('Delete', $component->html());

        $component->call('deleteItem', '.env')->assertNotified();

        $this->assertSame('SECRET=1', file_get_contents($this->root.'/.env'));
        $this->assertSame([], $component->get('trashItems'));
    }

    public function test_it_zips_a_folder_and_extracts_a_zip_from_the_page(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        mkdir($this->root.'/site');
        file_put_contents($this->root.'/site/index.php', '<?php');
        mkdir($this->root.'/other');
        file_put_contents($this->root.'/other/file.txt', 'data');

        $zip = new \ZipArchive;
        $zip->open($this->root.'/bundle.zip', \ZipArchive::CREATE);
        $zip->addFromString('inside.txt', 'unpacked');
        $zip->close();

        $component = Livewire::test(FileManager::class);

        $component->call('extractEntry', $this->indexOf($component, 'bundle.zip'));

        $this->assertSame('unpacked', file_get_contents($this->root.'/inside.txt'));

        $response = $component->call('zipEntry', $this->indexOf($component, 'other'));

        $this->assertNotNull($component->effects['download'] ?? null);
        $this->assertSame('other.zip', $response->effects['download']['name'] ?? null);

        $component->call('emptyTrash')->assertHasNoErrors();
    }

    private function indexOf($component, string $name): int
    {
        $index = collect($component->get('entries'))
            ->search(fn (array $entry): bool => $entry['name'] === $name);

        $this->assertIsInt($index);

        return $index;
    }
}
