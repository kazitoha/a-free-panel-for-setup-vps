<?php

namespace Tests\Unit;

use App\Services\Databases\DatabaseInspector;
use Tests\TestCase;

class DatabaseInspectorTest extends TestCase
{
    public function test_it_quotes_identifiers_and_escapes_backticks(): void
    {
        $inspector = new DatabaseInspector;

        $this->assertSame('`users`', $inspector->quoteIdentifier('users'));
        $this->assertSame('`weird``name`', $inspector->quoteIdentifier('weird`name'));
    }

    public function test_it_reports_unsupported_when_not_using_mysql(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.mysql_readonly.username' => null,
        ]);

        $this->assertFalse((new DatabaseInspector)->supported());
        $this->assertSame([], (new DatabaseInspector)->databases());
        $this->assertSame([], (new DatabaseInspector)->processList());
    }

    public function test_it_formats_sizes(): void
    {
        $inspector = new DatabaseInspector;

        $this->assertSame('512 B', $inspector->size(512));
        $this->assertSame('1.5 KB', $inspector->size(1536));
        $this->assertSame('2.0 MB', $inspector->size(2 * 1024 * 1024));
    }
}
