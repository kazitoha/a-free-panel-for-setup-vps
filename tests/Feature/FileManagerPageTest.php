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

    public function test_listing_shows_permissions_and_owner_metadata(): void
    {
        file_put_contents($this->root.'/note.txt', 'hello');

        $entries = app(\App\Services\Files\FileManager::class)->entries($this->root);
        $entry = collect($entries)->firstWhere('name', 'note.txt');

        $this->assertNotNull($entry);
        $this->assertMatchesRegularExpression('/^[0-7]{4}$/', $entry['permissions']);
        $this->assertStringContainsString(':', $entry['owner']);

        $this->actingAs(User::factory()->create());

        Livewire::test(FileManager::class)
            ->assertSee('Owner')
            ->assertSee($entry['permissions'])
            ->assertSee($entry['owner']);
    }

    public function test_file_manager_page_loads(): void
    {
        $user = User::factory()->create();

        $uploadMaxMb = (int) floor(((int) config('panel.file_manager_upload_max_kb')) / 1024);

        $this->actingAs($user)->get('/admin/files')
            ->assertOk()
            ->assertSee("Maximum {$uploadMaxMb} MB per file");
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

    public function test_it_opens_and_cancels_the_create_and_upload_panels(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        Livewire::test(FileManager::class)
            ->call('beginCreate', 'folder')
            ->assertSet('creating', 'folder')
            ->assertSee('Create a new folder')
            ->call('cancelCreate')
            ->assertSet('creating', null)
            ->call('toggleUpload')
            ->assertSet('uploadOpen', true)
            ->call('toggleUpload')
            ->assertSet('uploadOpen', false);
    }

    public function test_it_uses_the_header_checkbox_to_select_and_clear_all_items(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        file_put_contents($this->root.'/a.txt', 'a');
        mkdir($this->root.'/folder');
        file_put_contents($this->root.'/.env', 'SECRET=1');

        $component = Livewire::test(FileManager::class)->set('showHidden', true);

        $component->call('toggleSelectAll')->assertCount('selected', 2);
        $component->call('toggleSelectAll')->assertCount('selected', 0);
    }

    public function test_it_copies_a_single_entry_through_the_row_transfer_action(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        file_put_contents($this->root.'/one.txt', 'one');
        mkdir($this->root.'/archive');

        $component = Livewire::test(FileManager::class);

        $component
            ->call('beginEntryTransfer', $this->indexOf($component, 'one.txt'), 'copy')
            ->assertSet('selected', ['one.txt'])
            ->assertSet('transferAction', 'copy')
            ->call('browseDestination', 'archive')
            ->call('confirmTransfer')
            ->assertHasNoErrors();

        $this->assertSame('one', file_get_contents($this->root.'/archive/one.txt'));
        $this->assertFileExists($this->root.'/one.txt');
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

    public function test_it_accepts_an_upload_larger_than_the_livewire_default_of_12_mb(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        // 20 MB: over Livewire's default temporary-upload rule (12 MB) but under
        // the File Manager limit, so both stages must agree.
        Livewire::test(FileManager::class)
            ->set('uploads', [UploadedFile::fake()->create('bundle.zip', 20 * 1024)])
            ->call('uploadFiles')
            ->assertHasNoErrors();

        $this->assertFileExists($this->root.'/bundle.zip');
    }

    public function test_it_does_not_save_an_upload_above_the_configured_limit(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $overLimitKb = (int) config('panel.file_manager_upload_max_kb') + 1024;

        // Livewire drops the file before it reaches the component, which is why
        // the page now warns about the size in the browser instead of only
        // reporting "The uploads field is required".
        Livewire::test(FileManager::class)
            ->set('uploads', [UploadedFile::fake()->create('huge.zip', $overLimitKb)])
            ->call('uploadFiles')
            ->assertHasErrors();

        $this->assertFileDoesNotExist($this->root.'/huge.zip');
    }

    public function test_the_livewire_temporary_upload_rule_matches_the_file_manager_limit(): void
    {
        $limitKb = (int) config('panel.file_manager_upload_max_kb');

        $this->assertGreaterThan(12288, $limitKb);
        $this->assertContains('max:'.$limitKb, config('livewire.temporary_file_upload.rules'));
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

    public function test_it_bulk_selects_zips_and_deletes_items(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        file_put_contents($this->root.'/a.txt', 'a');
        file_put_contents($this->root.'/b.txt', 'b');
        file_put_contents($this->root.'/.env', 'SECRET=1');
        mkdir($this->root.'/folder');
        file_put_contents($this->root.'/folder/c.txt', 'c');

        $component = Livewire::test(FileManager::class)->set('showHidden', true);

        $component->call('selectAll')->assertCount('selected', 3);

        $download = $component->call('bulkZip');
        $this->assertNotNull($download->effects['download'] ?? null);

        $component->call('bulkTrash')->assertHasNoErrors();

        $this->assertFileDoesNotExist($this->root.'/a.txt');
        $this->assertFileDoesNotExist($this->root.'/b.txt');
        $this->assertDirectoryDoesNotExist($this->root.'/folder');
        $this->assertFileExists($this->root.'/.env');
        $this->assertCount(3, $component->get('trashItems'));
        $this->assertSame([], $component->get('selected'));
    }

    public function test_it_moves_and_copies_selected_items_into_a_destination_folder(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        file_put_contents($this->root.'/one.txt', 'one');
        file_put_contents($this->root.'/two.txt', 'two');
        mkdir($this->root.'/archive');
        mkdir($this->root.'/inbox');

        $component = Livewire::test(FileManager::class)
            ->set('selected', ['one.txt', 'two.txt'])
            ->call('beginTransfer', 'copy')
            ->assertSet('transferAction', 'copy')
            ->call('browseDestination', 'archive')
            ->call('confirmTransfer')
            ->assertHasNoErrors();

        $this->assertSame('one', file_get_contents($this->root.'/archive/one.txt'));
        $this->assertSame('two', file_get_contents($this->root.'/archive/two.txt'));
        $this->assertFileExists($this->root.'/one.txt');

        $component
            ->set('selected', ['one.txt'])
            ->call('beginTransfer', 'move')
            ->call('browseDestination', 'inbox')
            ->call('confirmTransfer')
            ->assertHasNoErrors();

        $this->assertFileDoesNotExist($this->root.'/one.txt');
        $this->assertSame('one', file_get_contents($this->root.'/inbox/one.txt'));
        $this->assertNull($component->get('transferAction'));
    }

    public function test_bulk_operations_report_errors_for_conflicting_names(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        file_put_contents($this->root.'/one.txt', 'new');
        mkdir($this->root.'/archive');
        file_put_contents($this->root.'/archive/one.txt', 'old');

        Livewire::test(FileManager::class)
            ->set('selected', ['one.txt'])
            ->call('beginTransfer', 'move')
            ->call('browseDestination', 'archive')
            ->call('confirmTransfer')
            ->assertNotified();

        $this->assertSame('new', file_get_contents($this->root.'/one.txt'));
        $this->assertSame('old', file_get_contents($this->root.'/archive/one.txt'));
    }

    public function test_folder_tabs_track_navigation_and_can_be_closed(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        mkdir($this->root.'/docs/sub', 0755, true);

        $component = Livewire::test(FileManager::class)
            ->assertSet('openTabs', ['']);

        $component->call('openDirectory', 'docs')
            ->assertSet('path', 'docs')
            ->assertSet('openTabs', ['', 'docs']);

        $component->call('openDirectory', 'docs/sub')
            ->assertSet('openTabs', ['', 'docs', 'docs/sub']);

        $component->call('openTab', '')
            ->assertSet('path', '')
            ->assertSet('openTabs', ['', 'docs', 'docs/sub']);

        $component->call('closeTab', 1)
            ->assertSet('openTabs', ['', 'docs/sub']);

        $component->call('openTab', 'docs/sub')
            ->assertSet('path', 'docs/sub');

        $component->call('closeTab', 1)
            ->assertSet('openTabs', [''])
            ->assertSet('path', '');

        $component->call('openDirectory', 'docs')
            ->call('newTab')
            ->assertSet('path', '')
            ->assertSet('openTabs', ['', 'docs']);
    }

    public function test_it_sorts_entries_by_column_and_toggles_direction(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        mkdir($this->root.'/z-folder');
        file_put_contents($this->root.'/b.txt', 'bb');
        file_put_contents($this->root.'/a.txt', 'a');
        file_put_contents($this->root.'/c.txt', 'ccc');

        $component = Livewire::test(FileManager::class);

        $this->assertSame(['z-folder', 'a.txt', 'b.txt', 'c.txt'], array_column($component->get('entries'), 'name'));

        $component->call('sort', 'size');
        $this->assertSame(['z-folder', 'a.txt', 'b.txt', 'c.txt'], array_column($component->get('entries'), 'name'));

        $component->call('sort', 'size')
            ->assertSet('sortBy', 'size')
            ->assertSet('sortDirection', 'desc');

        $this->assertSame(['z-folder', 'c.txt', 'b.txt', 'a.txt'], array_column($component->get('entries'), 'name'));
    }

    public function test_it_calculates_a_folder_size_on_demand(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        mkdir($this->root.'/site/nested', 0755, true);
        file_put_contents($this->root.'/site/index.php', str_repeat('a', 100));
        file_put_contents($this->root.'/site/nested/readme.txt', str_repeat('b', 50));

        $component = Livewire::test(FileManager::class);

        $component->call('calculateSize', $this->indexOf($component, 'site'))
            ->assertHasNoErrors()
            ->assertSet('calculatedSizes', ['site' => 150])
            ->assertSee('150 B');
    }

    public function test_renaming_and_deleting_folders_updates_open_tabs(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        mkdir($this->root.'/docs/sub', 0755, true);

        $component = Livewire::test(FileManager::class)
            ->call('openDirectory', 'docs')
            ->call('openDirectory', 'docs/sub')
            ->call('openTab', '');

        $component
            ->call('startRename', 'docs')
            ->set('renameValue', 'manual')
            ->call('renameItem')
            ->assertHasNoErrors();

        $this->assertSame(['', 'manual', 'manual/sub'], $component->get('openTabs'));

        $component->call('deleteItem', 'manual')->assertHasNoErrors();

        $this->assertSame([''], $component->get('openTabs'));
        $this->assertDirectoryDoesNotExist($this->root.'/manual');
    }

    private function indexOf($component, string $name): int
    {
        $index = collect($component->get('entries'))
            ->search(fn (array $entry): bool => $entry['name'] === $name);

        $this->assertIsInt($index);

        return $index;
    }
}
