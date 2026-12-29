<?php
declare(strict_types=1);

namespace ImpactGraph\Shopware;

use ImpactGraph\ClassRepository;
use PhpParser\{ConstExprEvaluationException, ConstExprEvaluator, Node, NodeFinder, NodeTraverser, ParserFactory};
use PhpParser\Node\Expr;
use PhpParser\NodeVisitor\NameResolver;

/** Texts in class constants, without running the class. They are names of events and paths of routes. */
final class Constants
{
    /** @var array<string, array<string, Expr>> class => constant => value */
    private array $byClass = [];

    public function __construct(private readonly ClassRepository $classes)
    {
    }

    /** @return string|false false if the value is not known or not a text */
    public function text(string $class, string $name): string|false
    {
        if (strtolower($name) === 'class') {
            return $class;
        }
        foreach ($this->classes->lineage($class) as $ancestor) {
            $value = $this->of($ancestor)[$name] ?? null;
            if ($value) {
                return $this->evaluate($value, $ancestor);
            }
        }
        return false;
    }

    /** @return string|false text of an expression in the code of a class, false if it is not known or not a text */
    public function evaluate(Expr $expression, string $class): string|false
    {
        $evaluator = new ConstExprEvaluator(function (Expr $value) use ($class): string {
            if ($value instanceof Expr\ClassConstFetch && $value->class instanceof Node\Name && $value->name instanceof Node\Identifier) {
                $text = $this->text($value->class->toLowerString() === 'self' ? $class : $value->class->toString(), $value->name->name);
                if ($text !== false) {
                    return $text;
                }
            }
            throw new ConstExprEvaluationException('not a text');
        });
        try {
            $text = $evaluator->evaluateSilently($expression);
        } catch (ConstExprEvaluationException) {
            return false;
        }
        return is_string($text) ? $text : false;
    }

    /** @return array<string, Expr> */
    private function of(string $class): array
    {
        $file = $this->classes->get($class)?->file;
        if ($file && !isset($this->byClass[$class])) {
            $this->byClass[$class] = [];
            // The class is known, so the file has no syntax error.
            $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse((string)file_get_contents($file)) ?? [];
            foreach ((new NodeFinder())->findInstanceOf((new NodeTraverser(new NameResolver()))->traverse($ast), Node\Stmt\ClassLike::class) as $node) {
                foreach ($node->getConstants() as $statement) {
                    foreach ($statement->consts as $constant) {
                        $this->byClass[(string)$node->namespacedName][$constant->name->name] = $constant->value;
                    }
                }
            }
        }
        return $this->byClass[$class] ?? [];
    }
}
