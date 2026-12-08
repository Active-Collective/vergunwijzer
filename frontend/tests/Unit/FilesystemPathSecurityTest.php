<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Path;

class FilesystemPathSecurityTest extends TestCase
{
    public function test_invalid_scheme_cannot_hide_a_path_outside_the_base_directory(): void
    {
        $basePath = '/srv/application/reports';
        $path = $basePath.'/generated://../../private.txt';

        $this->assertFalse(Path::isBasePath($basePath, $path));
        $this->assertSame('/srv/application/private.txt', Path::canonicalize($path));
    }

    public function test_valid_stream_scheme_is_preserved(): void
    {
        $this->assertSame('phar://archive/report.pdf', Path::makeAbsolute('phar://archive/./report.pdf', '/srv/application/reports'));
    }
}
