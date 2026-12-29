<?php
declare(strict_types=1);

namespace ImpactGraph\Tests;

use ImpactGraph\Graph;
use PHPUnit\Framework\Attributes\BeforeClass;

/** A small shop in a temporary folder with git, and assertions about its graph. */
trait Shop
{
    private string $root;

    /** Git sets these for a hook. With them the tests would commit into the repository of the hook. */
    #[BeforeClass]
    public static function forgetTheRepositoryOfAHook(): void
    {
        array_map(putenv(...), ['GIT_DIR', 'GIT_WORK_TREE', 'GIT_INDEX_FILE', 'GIT_COMMON_DIR', 'GIT_OBJECT_DIRECTORY', 'GIT_ALTERNATE_OBJECT_DIRECTORIES', 'GIT_PREFIX']);
    }

    private function changed(Graph $graph): array
    {
        return array_keys(array_filter($graph->nodes, static fn($n) => $n['level'] === 0));
    }

    private function assertEdge(Graph $graph, string $from, string $relation, string $to): void
    {
        self::assertArrayHasKey("$from|$to|$relation", $graph->edges);
    }

    private function write(string $path, string $content): void
    {
        @mkdir(dirname("$this->root/$path"), 0777, true);
        file_put_contents("$this->root/$path", $content);
    }

    private function commit(): void
    {
        $this->git('add', '-A');
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@example.com', '-c', 'commit.gpgsign=false', 'commit', '-qm', 'x');
    }

    private function git(string ...$args): void
    {
        exec(implode(' ', array_map('escapeshellarg', ['git', '-C', $this->root, ...$args])) . ' 2>&1', $output, $code);
        self::assertSame(0, $code, implode("\n", $output));
    }
}
