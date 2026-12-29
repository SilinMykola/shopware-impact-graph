<?php
declare(strict_types=1);

namespace ImpactGraph\Shopware;

use ImpactGraph\ClassInfo;
use PhpParser\{Node, NodeFinder, NodeTraverser, ParserFactory};
use PhpParser\Node\Expr;
use PhpParser\NodeVisitor\NameResolver;

/** Routes from attributes, and from comments before Shopware 6.5. The container does not list them. */
final class Routes
{
    /** @var array<string, array<string, list<string>>> file => method => routes */
    private array $byFile = [];

    /** @return list<string> HTTP methods and path */
    public function of(ClassInfo $class, string $method): array
    {
        $this->byFile[$class->file] ??= $this->read((string)file_get_contents($class->file));
        return $this->byFile[$class->file][strtolower("$class->name::$method")] ?? [];
    }

    private function read(string $code): array
    {
        if (!preg_match('/\bRoute\(/', $code)) {
            return [];
        }
        try {
            $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? [];
        } catch (\PhpParser\Error) {
            return []; // ClassRepository reports the file.
        }
        $ast = (new NodeTraverser(new NameResolver()))->traverse($ast);
        $result = [];
        foreach ((new NodeFinder())->findInstanceOf($ast, Node\Stmt\ClassLike::class) as $class) {
            $prefix = $this->routes($class)[0][1] ?? '';
            foreach ($class->getMethods() as $method) {
                foreach ($this->routes($method) as [$verbs, $path]) {
                    $result[strtolower("$class->namespacedName::$method->name")][] = ltrim("$verbs /" . ltrim($prefix . $path, '/'));
                }
            }
        }
        return $result;
    }

    /** @return list<array{string, string}> HTTP methods and path */
    private function routes(Node\Stmt\ClassLike|Node\Stmt\ClassMethod $node): array
    {
        $routes = [];
        foreach ($node->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if (preg_match('/^Symfony\\\\Component\\\\Routing\\\\(Attribute|Annotation)\\\\Route$/', $attribute->name->toString())) {
                    $arguments = [];
                    foreach ($attribute->args as $i => $argument) {
                        $arguments[$argument->name?->name ?? $i] = $this->strings($argument->value);
                    }
                    foreach ($arguments['path'] ?? $arguments[0] ?? [] as $path) {
                        $routes[] = [implode('|', $arguments['methods'] ?? []), $path];
                    }
                }
            }
        }
        // Text in quotes and brackets can have a bracket that does not end the comment.
        preg_match_all('/@Route\(((?:[^()"]|"[^"]*")*)\)/', (string)$node->getDocComment()?->getText(), $comments);
        foreach ($comments[1] as $comment) {
            if (preg_match('/^[\s*]*"([^"]*)"|\bpath\s*=\s*"([^"]*)"/', $comment, $path)) {
                preg_match('/\bmethods\s*=\s*(\{[^}]*\}|"[^"]*")/', $comment, $methods);
                preg_match_all('/\w+/', $methods[1] ?? '', $verbs);
                $routes[] = [implode('|', $verbs[0]), $path[2] ?? $path[1]];
            }
        }
        return $routes;
    }

    /** @return list<string> a text or a list of texts; Request::METHOD_GET is GET */
    private function strings(Expr $value): array
    {
        return match (true) {
            $value instanceof Node\Scalar\String_ => [$value->value],
            $value instanceof Expr\ClassConstFetch && $value->name instanceof Node\Identifier
                && str_starts_with($value->name->name, 'METHOD_') => [substr($value->name->name, strlen('METHOD_'))],
            $value instanceof Expr\Array_ => array_merge(...array_map(fn($item) => $this->strings($item->value), $value->items)),
            default => [],
        };
    }
}
