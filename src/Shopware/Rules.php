<?php
declare(strict_types=1);

namespace ImpactGraph\Shopware;

use ImpactGraph\{ClassInfo, ClassRepository, Graph, TypeResolver};

/** Decorators, event listeners, message handlers and console commands from the compiled container, and routes. */
final class Rules extends \ImpactGraph\Rules
{
    private const FROM_CONTAINER = 'Decorators, event listeners, message handlers and console commands';
    /** The method of the base class runs for every message. The one that it calls is of one handler. */
    private const HANDLERS = [
        self::TASKS . 'Handler' => 'run',
        // Before Shopware 6.5.
        'Shopware\Core\Framework\MessageQueue\Handler\AbstractMessageHandler' => 'handle',
    ];
    private const TASKS = 'Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask';

    private readonly TypeResolver $types;
    private readonly Routes $routes;
    private readonly Constants $constants;
    private ?Container $container = null;
    /** @var array<string, string> */
    private array $errors = [];
    /** @var array<string, list<array{string, string, string, int}>>|null event => class, method, file and line that dispatch it */
    private ?array $dispatched = null;

    /** @param list<array> $changes see ChangeDetector::detect() */
    public function __construct(private readonly Project $shopware, ClassRepository $classes, Graph $graph, array $changes)
    {
        parent::__construct($shopware, $classes, $graph);
        $this->types = new TypeResolver($classes);
        $this->constants = new Constants($classes);
        $this->routes = new Routes($this->constants);
        $files = $shopware->containers();
        if (!$files) {
            $graph->warnings[] = self::FROM_CONTAINER . ' are not shown: var/cache has no container of the debug mode. '
                . 'This command creates it: APP_ENV=dev APP_DEBUG=1 bin/console cache:clear';
            return;
        }
        $name = $shopware->relative($files[0]);
        try {
            $this->container = new Container($files[0]);
        } catch (\RuntimeException $e) {
            $this->errors[$name] = $e->getMessage();
            return;
        }
        if (count($files) > 1) {
            $graph->warnings[] = self::FROM_CONTAINER . " come from $name, the newest container of " . count($files) . '.';
        }
        if ($newer = $shopware->newerServiceFile((int)filemtime($files[0]), $this->container->classes)) {
            $graph->warnings[] = "$newer is newer than the container of Shopware. " . self::FROM_CONTAINER . ' can be outdated.';
        }
        $this->warnAboutInactivePlugins($changes);
    }

    /** Decorators, and the listeners of its events. */
    public function attached(string $id, string $class, string $method): void
    {
        foreach ($this->container->chains ?? [] as $service => $chain) {
            foreach ($chain as $position => $inner) {
                if (!$this->runs($inner, $class, $method)) {
                    continue;
                }
                foreach (array_slice($chain, 0, $position) as $i => $decorator) {
                    $declaring = $this->declaring($decorator, $method);
                    // A decorator that only inherits the changed method runs the same code and wraps nothing.
                    if ($declaring && $declaring->name !== $class) {
                        $to = $this->method($this->container->classes[$decorator], $declaring->methods[strtolower($method)]['name'], 1, null, 'decorator');
                        $count = count($chain) - 1;
                        $this->graph->edge($id, $to, 'decorated by',
                            ['note' => "decorator of $service" . ($count > 1 ? ', runs ' . ($i + 1) . " of $count" : '')]);
                    }
                }
            }
        }
        $info = $this->classes->get($class);
        foreach ($info ? $this->events($info, $method) : [] as [$event, , $known]) {
            $this->event($event, 1);
            $this->graph->edge($id, "event:$event", 'dispatches',
                ['note' => $known ? null : 'under a name that is built at runtime, its listeners are not known']);
            foreach ($known ? $this->container->listeners ?? [] : [] as $listener) {
                if ($listener['event'] === $event && $declaring = $this->declaring($listener['service'], $listener['method'])) {
                    $to = $this->method($this->container->classes[$listener['service']],
                        $declaring->methods[strtolower($listener['method'])]['name'], 2, null, 'observer');
                    $this->graph->edge("event:$event", $to, 'observed by', ['note' => "priority {$listener['priority']}"]);
                }
            }
        }
    }

    /** The decorated method, and the events of a listener. */
    public function spreadsTo(string $id, string $class, string $method, int $level): array
    {
        $next = [];
        foreach ($this->container->chains ?? [] as $service => $chain) {
            $decorated = array_pop($chain);
            $declaring = $this->declaring($decorated, $method);
            if ($declaring && $declaring->name !== $class && array_filter($chain, fn($decorator) => $this->runs($decorator, $class, $method))) {
                $name = $declaring->methods[strtolower($method)]['name'];
                $to = $this->method($declaring->name, $name, $level);
                $this->graph->edge($id, $to, 'changes result of', ['note' => "decorator of $service"]);
                if ($this->graph->nodes[$to]['level'] === $level) {
                    $next[$to] = [$declaring->name, $name];
                }
            }
        }
        foreach ($this->container->listeners ?? [] as $listener) {
            if (strcasecmp($listener['method'], $method) === 0 && $this->runs($listener['service'], $class, $method)) {
                $this->event($listener['event'], $level);
                $this->graph->edge($id, "event:{$listener['event']}", 'runs on', ['note' => "priority {$listener['priority']}"]);
                $this->dispatchers($listener['event'], $level + 1);
            }
        }
        return $next;
    }

    public function declaration(array $change): array
    {
        return [];
    }

    /** The container passes the target to every constructor parameter of the caller that has the receiver's type. */
    public function isCertain(?string $caller, string $receiver, string $target, string $method): bool
    {
        $constructor = $caller === null ? null : $this->classes->declaring($caller, '__construct');
        $params = array_filter($constructor?->methods['__construct']['params'] ?? [], fn($param) => $this->classes->isA($param[0], $receiver));
        if (!in_array($receiver, array_column($params, 0), true)) {
            return false;
        }
        $count = count(array_unique(array_column($params, 2)));
        foreach (array_keys($this->container->classes ?? [], $caller, true) as $service) {
            $given = array_filter($this->container->arguments[$service] ?? [],
                fn($argument) => $this->classes->isA($this->container->classes[$argument] ?? '', $receiver));
            // With fewer services than parameters it is not known what the others get.
            if (count($given) >= $count && !array_filter($given, fn($argument) => !$this->runs($argument, $target, $method))) {
                return true;
            }
        }
        return false;
    }

    public function errors(): array
    {
        return $this->errors;
    }

    protected function entryPoints(string $class, string $method): array
    {
        $declaring = $this->classes->declaring($class, $method);
        $entry = array_map(static fn($route) => "route: $route", $declaring ? $this->routes->of($declaring, $method) : []);
        foreach ($this->container->handlers ?? [] as ['message' => $message, 'service' => $service, 'method' => $runs]) {
            foreach ($runs === '__invoke' ? self::HANDLERS : [] as $base => $called) {
                if ($this->classes->isA($this->container->classes[$service] ?? '', $base)) {
                    $runs = $called;
                    break;
                }
            }
            if (strcasecmp($runs, $method) === 0 && $declaring && $this->runs($service, $declaring->name, $method)) {
                $entry[] = ($this->classes->isA($message, self::TASKS) ? 'scheduled task: ' : 'message: ') . $message;
            }
        }
        foreach (in_array(strtolower($method), ['execute', '__invoke'], true) && $declaring ? $this->container->commands ?? [] : [] as $name => $service) {
            if ($this->runs($service, $declaring->name, $method)) {
                $entry[] = "command: $name";
            }
        }
        return $entry;
    }

    protected function kind(string $class, string $method): string
    {
        return 'method';
    }

    private function declaring(string $service, string $method): ?ClassInfo
    {
        return $this->classes->declaring($this->container->classes[$service] ?? '', $method);
    }

    /** Does a call of the method on the service run the code of this class? */
    private function runs(string $service, string $class, string $method): bool
    {
        return $this->declaring($service, $method)?->name === $class;
    }

    private function event(string $event, int $level): void
    {
        $this->graph->node("event:$event", $level, 'event', str_contains($event, '\\')
            ? ['context' => 'event'] + $this->classData($event) : ['label' => $event, 'context' => 'event']);
    }

    /** @return list<array{string, int, bool}> events that a method dispatches: name or class, line, is the name known */
    private function events(ClassInfo $class, string $method): array
    {
        $events = [];
        foreach ($class->methods[strtolower($method)]['calls'] ?? [] as $call) {
            if (!isset($call[4])) {
                continue;
            }
            [, $receiver, $line, , [$argument, $second]] = $call;
            $dispatchers = array_filter($this->types->resolve($receiver, $class, strtolower($method)),
                fn($type) => $this->classes->isA($type, 'Psr\EventDispatcher\EventDispatcherInterface'));
            if (!$dispatchers) {
                continue;
            }
            $name = is_array($second) ? $this->constants->text(...$second) : $second;
            // Without a name of its own an event has the name of its class.
            foreach (is_string($name) ? [$name] : $this->types->resolve($argument, $class, strtolower($method)) as $event) {
                $events[] = [$event, $line, $name !== false];
            }
        }
        return $events;
    }

    private function dispatchers(string $event, int $level): void
    {
        $this->dispatched ??= $this->allDispatched();
        if (!isset($this->dispatched[$event]) && !str_contains($event, '\\')) {
            $warning = "What dispatches the event $event is not known: its name is built at runtime.";
            if (!in_array($warning, $this->graph->warnings, true)) {
                $this->graph->warnings[] = $warning;
            }
        }
        foreach ($this->dispatched[$event] ?? [] as [$class, $method, $file, $line]) {
            $this->graph->edge("event:$event", $this->method($class, $method, $level), 'dispatched by', ['file' => $file, 'line' => $line]);
        }
    }

    /** The event can be created in another file, so every file that dispatches something is read. */
    private function allDispatched(): array
    {
        $result = [];
        foreach ($this->project->files() as $file) {
            $path = $this->project->relative($file);
            if (Project::isTest($path) || !preg_match('/\bdispatch\s*\(/i', (string)file_get_contents($file))) {
                continue;
            }
            foreach ($this->classes->inFile($file) as $class) {
                foreach ($class->methods as $method) {
                    foreach ($this->events($class, $method['name']) as [$event, $line, $known]) {
                        if ($known) {
                            $result[$event][] = [$class->name, $method['name'], $path, $line];
                        }
                    }
                }
            }
        }
        return $result;
    }

    private function warnAboutInactivePlugins(array $changes): void
    {
        $plugins = [];
        foreach ($changes as $change) {
            $file = $change['file'] ?? $this->classes->get($change['class'] ?? '')?->file;
            if ($file && preg_match('~^custom/(static-)?plugins/[^/]+~', $this->project->relative($file), $m)) {
                $plugins[$m[0]] = true;
            }
        }
        foreach (array_keys($plugins) as $plugin) {
            if (!$this->shopware->isActive($this->shopware->root . "/$plugin", $this->container->classes)) {
                $this->graph->warnings[] = "The plugin $plugin has no service in the container, so it is not active. "
                    . 'Its ' . lcfirst(self::FROM_CONTAINER) . ' are not shown.';
            }
        }
    }
}
