<?php
declare(strict_types=1);

namespace ImpactGraph\Tests;

use ImpactGraph\Graph;

/** A small shop in a temporary folder with git, and assertions about its graph. */
trait Shop
{
    private string $root;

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
