<?php

namespace Tests\Unit\Services;

use App\Services\Monitoring\DiskUsage;
use PHPUnit\Framework\TestCase;

class DiskUsageTest extends TestCase
{
    public function test_parse_size_lines_reads_sizes_and_paths(): void
    {
        $rows = DiskUsage::parseSizeLines("123\t/var/www\n45\t/var/log\n");

        $this->assertSame([
            ['bytes' => 123, 'path' => '/var/www'],
            ['bytes' => 45, 'path' => '/var/log'],
        ], $rows);
    }

    public function test_parse_size_lines_ignores_noise(): void
    {
        $rows = DiskUsage::parseSizeLines("du: cannot read directory\nnot a size\ntotal 5\n\n");

        $this->assertSame([], $rows);
    }

    public function test_human_bytes_formats_binary_units(): void
    {
        $this->assertSame('1.0 GB', DiskUsage::humanBytes(1024 ** 3));
        $this->assertSame('512.0 MB', DiskUsage::humanBytes(512 * 1024 ** 2));
        $this->assertSame('0 B', DiskUsage::humanBytes(0));
    }
}
