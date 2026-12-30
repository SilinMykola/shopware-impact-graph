<?php
declare(strict_types=1);

namespace ImpactGraph\Tests;

use PHPUnit\Framework\TestCase;

final class StructureTest extends TestCase
{
    public function testACloneWithoutPackagesNamesTheCommand(): void
    {
        $clone = sys_get_temp_dir() . '/impact-clone ' . bin2hex(random_bytes(6));
        mkdir("$clone/bin", 0777, true);
        try {
            copy(dirname(__DIR__) . '/bin/impact-graph', "$clone/bin/impact-graph");
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$clone/bin/impact-graph") . ' diff 2>&1', $output, $code);
            self::assertSame(1, $code);
            self::assertSame(['The packages of this tool are not installed. Run: composer install --no-dev --working-dir='
                . escapeshellarg((string)realpath($clone))], $output);
        } finally {
            array_map('unlink', glob("$clone/bin/*") ?: []);
            rmdir("$clone/bin");
            rmdir($clone);
        }
    }
}
