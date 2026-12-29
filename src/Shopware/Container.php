<?php
declare(strict_types=1);

namespace ImpactGraph\Shopware;

/** The services as Symfony compiled them. It writes this file only in debug mode. */
final class Container
{
    private const XMLNS = 'http://symfony.com/schema/dic/services';

    /** @var array<string, string> service => class */
    public readonly array $classes;
    /** @var array<string, list<string>> service => services that its constructor receives */
    public readonly array $arguments;
    /** @var array<string, list<string>> decorated service => its decorators, the first one runs first, then the service itself */
    public readonly array $chains;
    /** @var list<array{event: string, service: string, method: string, priority: int}> in the order in which they run */
    public readonly array $listeners;
    /** @var list<array{message: string, service: string, method: string}> */
    public readonly array $handlers;
    /** @var array<string, string> name of a console command => service */
    public readonly array $commands;
    /** @var array<string, string> */
    private array $aliases = [];

    /** @throws \RuntimeException */
    public function __construct(string $file)
    {
        $document = new \DOMDocument();
        $xml = (string)@file_get_contents($file);
        if ($xml === '' || !@$document->loadXML($xml, LIBXML_NONET)) {
            throw new \RuntimeException('invalid XML');
        }
        $classes = $arguments = $inner = $decorated = $listeners = $handled = $wrapped = $commands = $code = [];
        foreach ($document->getElementsByTagNameNS(self::XMLNS, 'service') as $service) {
            $id = self::id($service);
            if ($service->hasAttribute('alias')) {
                $this->aliases[$id] = $service->getAttribute('alias');
                continue;
            }
            $classes[$id] = $service->getAttribute('class');
            $values = array_values(array_filter(self::elements($service), static fn($child) => $child->localName === 'argument'));
            if ($classes[$id] === 'Symfony\Component\Messenger\Handler\HandlersLocator') {
                foreach (self::elements($values[0]) as $message) {
                    foreach (self::elements($message) as $handler) {
                        $handled[] = [$message->getAttribute('key'), self::id($handler)];
                    }
                }
            } elseif (str_starts_with($id, '.messenger.method_on_object_wrapper.')) {
                [$handler, $method] = self::elements($values[0]);
                $wrapped[$id] = [self::id($handler), $method->textContent];
            } elseif ($classes[$id] === 'Symfony\Component\Console\CommandLoader\ContainerCommandLoader') {
                foreach (self::elements($values[1]) as $command) {
                    $commands[$command->getAttribute('key')] = $command->textContent;
                }
            }
            foreach ($service->childNodes as $child) {
                if ($child->localName === 'argument' && $child->getAttribute('type') === 'service') {
                    $arguments[$id][] = self::id($child);
                } elseif ($child->localName === 'tag' && $child->getAttribute('name') === 'container.decorator') {
                    if ($child->getAttribute('inner')) {
                        $inner[$id] = $child->getAttribute('inner');
                    }
                    $decorated[$child->getAttribute('id')] = true;
                } elseif ($child->localName === 'call' && $child->getAttribute('method') === 'setCode'
                    && $classes[$id] === 'Symfony\Component\Console\Command\Command') {
                    // Symfony wraps a command that does not extend its class.
                    $code[$id] = self::id(self::elements($child)[0]);
                } elseif ($child->localName === 'call' && $child->getAttribute('method') === 'addListener') {
                    [$event, $callback, $priority] = self::elements($child) + [null, null, null];
                    [$listener, $method] = $callback?->getAttribute('type') === 'collection' ? self::elements($callback) + [null, null] : [$callback, null];
                    if (!$listener) {
                        continue;
                    }
                    $listeners[] = ['event' => $event->textContent, 'service' => self::id($listener),
                        'method' => $method?->textContent ?? '__invoke', 'priority' => (int)$priority?->textContent];
                }
            }
        }
        $this->classes = $classes;
        $this->arguments = array_map(fn($ids) => array_map($this->resolve(...), $ids), $arguments);
        $chains = [];
        // The tag of the last decorator names the innermost service, so it does not show the decorators between them.
        $inner = $this->wrappedServices() + $inner;
        foreach (array_keys($decorated + $this->decoratedByName($inner, array_map($this->resolve(...), array_keys($decorated)))) as $id) {
            $chains[$id] = $this->chain($this->resolve($id), $inner);
        }
        $this->chains = $chains;
        usort($listeners, static fn($a, $b) => $b['priority'] <=> $a['priority']);
        $this->commands = array_map(fn($id) => $this->resolve($code[$this->resolve($id)] ?? $id), $commands);
        $handlers = [];
        foreach ($handled as [$message, $descriptor]) {
            $service = $this->arguments[$this->resolve($descriptor)][0] ?? '';
            // Symfony wraps a handler with a method other than __invoke.
            [$service, $method] = $wrapped[$service] ?? [$service, '__invoke'];
            $handlers[] = ['message' => $message, 'service' => $this->resolve($service), 'method' => $method];
        }
        $this->handlers = $handlers;
        $this->listeners = array_map(fn($listener) => ['service' => $this->resolve($listener['service'])] + $listener, $listeners);
    }

    /**
     * Symfony gives the wrapped service the name "<decorator>.inner" if the decorator does not choose another one.
     *
     * @return array<string, string> decorator => wrapped service
     */
    private function wrappedServices(): array
    {
        $inner = [];
        foreach (array_keys($this->classes + $this->aliases) as $id) {
            $decorator = preg_replace('/\.inner$/', '', $id);
            if ($decorator !== $id && isset($this->classes[$decorator])) {
                $inner[$decorator] = $id;
            }
        }
        return $inner;
    }

    /**
     * Symfony 5.4 writes no tag, newer versions write none if the decorated name was an alias already.
     * The decorated name is an alias of the last decorator.
     *
     * @param array<string, string> $inner
     * @param list<string> $tagged last decorators with a tag
     * @return array<string, true>
     */
    private function decoratedByName(array $inner, array $tagged): array
    {
        $names = [];
        foreach ($this->aliases as $name => $service) {
            $names[$service][] = $name;
        }
        $decorated = [];
        foreach (array_diff(array_keys($inner), array_map($this->resolve(...), $inner), $tagged) as $last) {
            $chain = $this->chain($last, $inner);
            $class = $this->classes[end($chain)] ?? '';
            // Several names can lead to the decorator. In Shopware the decorated service is named after its class.
            $candidates = $names[$last] ?? [$last];
            $decorated[in_array($class, $candidates, true) ? $class : $candidates[0]] = true;
        }
        return $decorated;
    }

    /**
     * @param array<string, string> $inner
     * @return list<string>
     */
    private function chain(string $service, array $inner): array
    {
        for ($chain = []; $service !== null && !in_array($service, $chain, true); $service = isset($inner[$service]) ? $this->resolve($inner[$service]) : null) {
            $chain[] = $service;
        }
        return $chain;
    }

    private function resolve(string $id): string
    {
        for ($seen = []; isset($this->aliases[$id]) && !isset($seen[$id]); $id = $this->aliases[$id]) {
            $seen[$id] = true;
        }
        return $id;
    }

    /** The name of a service or of the service in an argument. A service can be described inside the argument, without a name. */
    private static function id(\DOMElement $element): string
    {
        $service = $element->localName === 'argument' ? self::elements($element)[0] ?? $element : $element;
        return $element->getAttribute('id') ?: $service->getNodePath();
    }

    /** @return list<\DOMElement> */
    private static function elements(\DOMElement $parent): array
    {
        return array_values(array_filter(iterator_to_array($parent->childNodes), static fn($n) => $n instanceof \DOMElement));
    }
}
