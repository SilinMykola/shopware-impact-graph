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

    public function __construct(private readonly Constants $constants)
    {
    }

    /** @return list<string> HTTP methods and path */
    public function of(ClassInfo $class, string $method): array
    {
        $this->byFile[$class->file] ??= $this->read((string)file_get_contents($class->file));
        return $this->byFile[$class->file][strtolower("$class->name::$method")] ?? [];
    }

    private function read(string $code): array
    {
        if (!str_contains($code, 'Route')) {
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
            $name = (string)$class->namespacedName;
            $own = $this->routes($class, $name);
            [$verbs, $prefix] = $own[0] ?? [[], ''];
            $routes = [];
            foreach ($class->getMethods() as $method) {
                foreach ($this->routes($method, $name) as [$more, $path]) {
                    $routes[] = [$method->name->name, [...$verbs, ...$more], $prefix . $path];
                }
            }
            if (!$routes && $class->getMethod('__invoke')) {
                $routes = array_map(static fn($route) => ['__invoke', ...$route], $own);
            }
            foreach ($routes as [$method, $verbs, $path]) {
                $result[strtolower("$name::$method")][] = ltrim(implode('|', array_unique($verbs)) . ' /' . ltrim($path, '/'));
            }
        }
        return $result;
    }

    /** @return list<array{list<string>, string}> HTTP methods and path, which is empty if it is not given */
    private function routes(Node\Stmt\ClassLike|Node\Stmt\ClassMethod $node, string $class): array
    {
        $routes = [];
        foreach ($node->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if (preg_match('/^Symfony\\\\Component\\\\Routing\\\\(Attribute|Annotation)\\\\Route$/', $attribute->name->toString())) {
                    $arguments = [];
                    foreach ($attribute->args as $i => $argument) {
                        $arguments[$argument->name?->name ?? $i] = $this->strings($argument->value, $class);
                    }
                    foreach ($arguments['path'] ?? $arguments[0] ?? [''] as $path) {
                        $routes[] = [$arguments['methods'] ?? $arguments[6] ?? [], $path];
                    }
                }
            }
        }
        // Text in quotes and brackets can have a bracket that does not end the comment.
        preg_match_all('/@Route\(((?:[^()"]|"[^"]*")*)\)/', (string)$node->getDocComment()?->getText(), $comments);
        foreach ($comments[1] as $comment) {
            preg_match('/^[\s*]*"([^"]*)"|\bpath\s*=\s*"([^"]*)"/', $comment, $path);
            preg_match('/\bmethods\s*=\s*(\{[^}]*\}|"[^"]*")/', $comment, $methods);
            preg_match_all('/\w+/', $methods[1] ?? '', $verbs);
            $routes[] = [$verbs[0], $path[2] ?? $path[1] ?? ''];
        }
        return $routes;
    }

    /** @return list<string> a text or a list of texts; Request::METHOD_GET is GET, null is an empty text */
    private function strings(Expr $value, string $class): array
    {
        return match (true) {
            $value instanceof Expr\ConstFetch && $value->name->toLowerString() === 'null' => [''],
            $value instanceof Expr\ClassConstFetch && $value->name instanceof Node\Identifier
                && str_starts_with($value->name->name, 'METHOD_') => [substr($value->name->name, strlen('METHOD_'))],
            $value instanceof Expr\Array_ => array_merge(...array_map(fn($item) => $this->strings($item->value, $class), $value->items)),
            default => array_values(array_filter([$this->constants->evaluate($value, $class)], is_string(...))),
        };
    }
}
