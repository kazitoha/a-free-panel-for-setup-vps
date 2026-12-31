<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageDatabases;
use App\Models\User;
use App\Services\Databases\DatabaseInspector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class DatabaseExplainTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.mysql_readonly' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'username' => 'fake_readonly',
            ],
        ]);

        DB::purge('mysql_readonly');
    }

    public function test_explain_runs_only_for_single_select_statements(): void
    {
        $inspector = app(DatabaseInspector::class);

        $this->assertTrue($inspector->supported());

        $rows = $inspector->explain('SELECT 1 AS answer;');
        $this->assertNotEmpty($rows);

        foreach (['UPDATE users SET name = 1', 'SELECT 1; DROP TABLE users', ''] as $sql) {
            try {
                $inspector->explain($sql);
                $this->fail('Expected statement to be rejected: '.$sql);
            } catch (RuntimeException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function test_database_page_exposes_the_explain_action_for_slow_queries(): void
    {
        $this->actingAs(User::factory()->create());

        $this->mock(DatabaseInspector::class, function ($mock): void {
            $mock->shouldReceive('supported')->andReturn(true);
            $mock->shouldReceive('status')->andReturn([]);
            $mock->shouldReceive('topTables')->andReturn([]);
            $mock->shouldReceive('processList')->andReturn([]);
            $mock->shouldReceive('slowQueries')->andReturn([
                [
                    'start_time' => '2026-12-27 10:00:00',
                    'user_host' => 'app[app] @ localhost',
                    'query_time' => 2.5,
                    'sql_text' => 'SELECT 1',
                ],
            ]);
            $mock->shouldReceive('explain')->once()->with('SELECT 1')->andReturn([
                ['id' => 2, 'select_type' => 'SIMPLE', 'table' => null],
            ]);
            $mock->shouldReceive('size')->andReturn('1 KB');
        });

        Livewire::test(ManageDatabases::class)
            ->call('setTab', 'health')
            ->call('explainSlowQuery', 0)
            ->assertSet('explainSql', 'SELECT 1')
            ->assertSet('explainRows.0.select_type', 'SIMPLE')
            ->call('closeExplain')
            ->assertSet('explainSql', null);
    }
}
