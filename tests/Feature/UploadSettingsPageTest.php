<?php

namespace Tests\Feature;

use App\Filament\Pages\FileManager;
use App\Filament\Pages\ManageUploadSettings;
use App\Models\User;
use App\Services\Files\UploadSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

class UploadSettingsPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_save_a_new_file_upload_limit(): void
    {
        $this->app->instance(UploadSettings::class, new UploadSettings(500));

        $user = User::factory()->create();
        $this->actingAs($user);

        Livewire::test(ManageUploadSettings::class)
            ->assertSet('data.file_manager_upload_max_mb', 50)
            ->set('data.file_manager_upload_max_mb', 256)
            ->call('save')
            ->assertHasNoErrors()
            ->assertNotified();

        $this->assertSame(256, app(UploadSettings::class)->maxMegabytes());
        $this->assertDatabaseHas('activity_logs', [
            'event' => 'settings.update',
            'description' => 'Updated file upload limit to 256 MB',
        ]);
        $this->assertContains('max:262144', config('livewire.temporary_file_upload.rules'));

        $this->get('/admin/files')
            ->assertOk()
            ->assertSee('Maximum 256 MB per file');
    }

    public function test_upload_limit_cannot_exceed_the_server_limit(): void
    {
        $this->app->instance(UploadSettings::class, new UploadSettings(100));

        $user = User::factory()->create();
        $this->actingAs($user);

        Livewire::test(ManageUploadSettings::class)
            ->set('data.file_manager_upload_max_mb', 256)
            ->call('save')
            ->assertHasErrors(['data.file_manager_upload_max_mb']);

        $this->assertSame(50, app(UploadSettings::class)->maxMegabytes());
    }

    public function test_saved_limit_is_enforced_by_file_manager_validation(): void
    {
        $this->app->instance(UploadSettings::class, new UploadSettings(500));

        $user = User::factory()->create();
        $this->actingAs($user);

        Livewire::test(ManageUploadSettings::class)
            ->set('data.file_manager_upload_max_mb', 1)
            ->call('save')
            ->assertHasNoErrors();

        Livewire::test(FileManager::class)
            ->set('uploads', [UploadedFile::fake()->create('too-big.zip', 1537)])
            ->call('uploadFiles')
            ->assertHasErrors();
    }
}
