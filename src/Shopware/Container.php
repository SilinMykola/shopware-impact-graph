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
        $classes = $arguments = $inner = $decorated = $listeners = [];
        foreach ($document->getElementsByTagNameNS(self::XMLNS, 'service') as $service) {
            $id = self::id($service);
            if ($service->hasAttribute('alias')) {
                $this->aliases[$id] = $service->getAttribute('alias');
                continue;
            }
            $classes[$id] = $service->getAttribute('class');
            foreach ($service->childNodes as $child) {
                if ($child->localName === 'argument' && $child->getAttribute('type') === 'service') {
                    $arguments[$id][] = self::id($child);
                } elseif ($child->localName === 'tag' && $child->getAttribute('name') === 'container.decorator') {
                    $inner[$id] = $child->getAttribute('inner');
                    $decorated[$child->getAttribute('id')] = true;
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
        foreach (array_keys($decorated) as $id) {
            $service = $this->resolve($id);
            while (isset($inner[$service]) && !in_array($service, $chains[$id] ?? [], true)) {
                $chains[$id][] = $service;
                $service = $this->resolve($inner[$service]);
            }
            $chains[$id][] = $service;
        }
        $this->chains = $chains;
        usort($listeners, static fn($a, $b) => $b['priority'] <=> $a['priority']);
        $this->listeners = array_map(fn($listener) => ['service' => $this->resolve($listener['service'])] + $listener, $listeners);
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
