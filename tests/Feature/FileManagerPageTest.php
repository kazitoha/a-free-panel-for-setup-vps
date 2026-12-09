<?php

namespace Tests\Feature;

use App\Filament\Pages\FileManager;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

class FileManagerPageTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/panel-file-manager-page-'.bin2hex(random_bytes(6));
        mkdir($this->root, 0755, true);

        config(['panel.file_manager_roots' => [$this->root]]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);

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
}
