<?php
declare(strict_types=1);

namespace ImpactGraph\Shopware;

use ImpactGraph\{ClassRepository, Graph};

/** What Shopware connects outside PHP code. */
final class Rules extends \ImpactGraph\Rules
{
    public function __construct(Project $project, ClassRepository $classes, Graph $graph)
    {
        parent::__construct($project, $classes, $graph);
        $graph->warnings[] = 'Decorators, event listeners and routes of Shopware are not shown yet.';
    }

    public function attached(string $id, string $class, string $method): void
    {
    }

    public function spreadsTo(string $id, string $class, string $method, int $level): array
    {
        return [];
    }

    public function declaration(array $change): array
    {
        return [];
    }

    public function isCertain(?string $caller, string $receiver, string $target, string $method): bool
    {
        return false;
    }

    public function errors(): array
    {
        return [];
    }

    protected function entryPoints(string $class, string $method): array
    {
        return [];
    }

    protected function kind(string $class, string $method): string
    {
        return 'method';
    }
}
