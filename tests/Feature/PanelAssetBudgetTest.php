<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PanelAssetBudgetTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_code_editor_bundle_only_loads_on_the_file_manager_page(): void
    {
        if (! extension_loaded('intl')) {
            $this->markTestSkipped('Filament tables need the intl extension; the production server has it.');
        }

        config([
            'panel.file_manager_roots' => [sys_get_temp_dir()],
            'panel.file_manager_trash_path' => sys_get_temp_dir().'/panel-trash',
        ]);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/admin')
            ->assertOk()
            ->assertDontSee('file-editor', false);

        $this->actingAs($user)
            ->get('/admin/files')
            ->assertOk()
            ->assertSee('file-editor', false);
    }
}
