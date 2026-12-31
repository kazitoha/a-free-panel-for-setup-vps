<?php

namespace Tests\Unit\Services;

use App\Services\Files\LogViewer;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

class LogViewerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/panel-logs-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0755, true);

        config(['panel.log_viewer_paths' => [$this->directory]]);

        file_put_contents($this->directory.'/laravel.log', implode("\n", [
            '[2026-12-09 10:00:00] production.INFO: Site check finished',
            '[2026-12-09 10:01:00] production.ERROR: Something broke',
            'stack trace line one',
            'stack trace line two',
            '[2026-12-09 10:02:00] production.WARNING: Disk almost full',
            '[2026-12-09 10:03:00] production.DEBUG: Cache hit',
        ]));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_it_lists_log_files_in_the_configured_directories(): void
    {
        file_put_contents($this->directory.'/other.log', 'x');
        file_put_contents($this->directory.'/notes.txt', 'not a log');

        $files = collect((new LogViewer)->files())->keyBy('name');

        $this->assertCount(2, $files);
        $this->assertTrue($files->has('laravel.log'));
        $this->assertTrue($files->has('other.log'));
    }

    public function test_it_parses_entries_and_keeps_multiline_messages_together(): void
    {
        $entries = (new LogViewer)->entries($this->directory.'/laravel.log');

        $this->assertCount(4, $entries);
        $this->assertSame('error', $entries[1]['level']);
        $this->assertStringContainsString('stack trace line two', $entries[1]['message']);
        $this->assertSame('info', $entries[0]['level']);
    }

    public function test_it_filters_by_level_and_search_and_limits_entries(): void
    {
        $viewer = new LogViewer;
        $path = $this->directory.'/laravel.log';

        $errors = $viewer->entries($path, level: 'error');
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('Something broke', $errors[0]['message']);

        $warnings = $viewer->entries($path, search: 'disk');
        $this->assertCount(1, $warnings);
        $this->assertSame('warning', $warnings[0]['level']);

        $this->assertCount(2, $viewer->entries($path, limit: 2));
    }

    public function test_it_refuses_paths_outside_the_configured_directories(): void
    {
        $outside = sys_get_temp_dir().'/panel-outside-'.bin2hex(random_bytes(6)).'.log';
        file_put_contents($outside, 'secret');

        try {
            $this->expectException(RuntimeException::class);

            (new LogViewer)->entries($outside);
        } finally {
            @unlink($outside);
        }
    }

    public function test_it_clears_a_log_file(): void
    {
        $viewer = new LogViewer;
        $path = $this->directory.'/laravel.log';

        $viewer->clear($path);

        $this->assertSame('', file_get_contents($path));
        $this->assertSame([], $viewer->entries($path));
    }
}
