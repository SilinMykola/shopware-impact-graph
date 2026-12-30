<?php
declare(strict_types=1);

namespace ImpactGraph\Tests;

use ImpactGraph\{Analyzer, Graph};
use ImpactGraph\Shopware\{Container, Project};
use PHPUnit\Framework\TestCase;

/** What the compiled container of Shopware adds to the graph. */
final class ShopwareContainerTest extends TestCase
{
    use Shop;

    private const CONTAINER = 'var/cache/dev_h1/Shopware_Core_KernelDevDebugContainer.xml';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/impact-container-' . bin2hex(random_bytes(6));
        $foo = static fn(string $namespace, string $class): string => "namespace $namespace; use Core\\AbstractFoo; class $class extends AbstractFoo { "
            . "public function __construct(private AbstractFoo \$decorated) {}\npublic function load() { return \$this->decorated->load(); } }";
        $files = [
            'bin/console' => '',
            '.gitignore' => "/var/*\n",
            'composer.json' => '{}',
            'composer.lock' => '{}',
            'vendor/composer/installed.json' => json_encode(['packages' => [
                ['name' => 'shopware/core', 'install-path' => '../shopware/core', 'autoload' => ['psr-4' => ['Core\\' => '']]],
                ['name' => 'psr/event-dispatcher', 'install-path' => '../psr/event-dispatcher', 'autoload' => ['psr-4' => ['Psr\\EventDispatcher\\' => 'src/']]],
            ]]),
            'vendor/psr/event-dispatcher/src/EventDispatcherInterface.php' => 'namespace Psr\EventDispatcher; interface EventDispatcherInterface { public function dispatch(object $event); }',
            'vendor/shopware/core/Bus.php' => 'namespace Core; interface Bus { public function dispatch(object $message); }',
            'vendor/shopware/core/AbstractFoo.php' => 'namespace Core; abstract class AbstractFoo { abstract public function load(); }',
            'vendor/shopware/core/Foo.php' => 'namespace Core; class Foo extends AbstractFoo { public function load() { return 1; } }',
            'vendor/shopware/core/CachedFoo.php' => $foo('Core', 'CachedFoo'),
            'vendor/shopware/core/Caller.php' => 'namespace Core; class Caller { public function __construct(private AbstractFoo $foo) {} public function run() { $this->foo->load(); } }',
            'vendor/shopware/core/Event/Loaded.php' => 'namespace Core\Event; class Loaded { public static function make() { return new self(); } }',
            'vendor/shopware/core/Event/Named.php' => 'namespace Core\Event; class Named {}',
            'vendor/shopware/core/Loader.php' => <<<'PHP'
                namespace Core; use Core\Event\{Loaded, Named}; use Psr\EventDispatcher\EventDispatcherInterface;
                class Loader { public function __construct(private EventDispatcherInterface $events, private Bus $bus) {}
                    public function created() { $this->events->dispatch(new Loaded()); }
                    public function variable() { $event = new Loaded(); $this->events->dispatch($event); }
                    public function named(string $name) { $this->events->dispatch(new Named(), $name); }
                    public function message() { $this->bus->dispatch(new Loaded()); }
                }
                PHP,
            'custom/plugins/Acme/composer.json' => '{"autoload": {"psr-4": {"Acme\\\\": "src/"}}}',
            'custom/plugins/Acme/src/OuterFoo.php' => $foo('Acme', 'OuterFoo'),
            'custom/plugins/Acme/src/Listener.php' => 'namespace Acme; class Listener { public function first() {} public function second() {} public function written() {} }',
            'custom/plugins/Acme/src/Resources/config/services.xml' => '<container/>',
            'custom/plugins/Off/composer.json' => '{"autoload": {"psr-4": {"Off\\\\": "src/"}}}',
            'custom/plugins/Off/src/Service.php' => 'namespace Off; class Service { public function run() {} }',
        ];
        foreach ($files as $path => $content) {
            $this->write($path, (str_ends_with($path, '.php') ? "<?php\n" : '') . $content);
        }
        $this->git('init', '-q');
        $this->commit();
        $this->container(self::DECORATED);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /**
     * As Symfony 6.4 and 7 write it: the decorated name is an alias of the last decorator, every ".inner" is the next one.
     * Only the last decorator has a tag, and this tag names the service inside all decorators.
     */
    private const DECORATED = <<<'XML'
        <service id="Core\Foo" alias="Acme\OuterFoo" public="true"/>
        <service id="Acme\OuterFoo" class="Acme\OuterFoo">
          <tag name="container.decorator" id="Core\Foo" inner="Core\CachedFoo.inner"/>
          <argument type="service" id="Core\CachedFoo"/>
        </service>
        <service id="Acme\OuterFoo.inner" alias="Core\CachedFoo"/>
        <service id="Core\CachedFoo" class="Core\CachedFoo">
          <argument type="service" id="Core\CachedFoo.inner"/>
        </service>
        <service id="Core\CachedFoo.inner" class="Core\Foo"/>
        <service id="Core\Caller" class="Core\Caller"><argument type="service" id="Core\Foo"/></service>
        XML;

    public function testDecoratorsWithAnotherInnerNameAndWithoutATag(): void
    {
        $this->container('<service id="Core\BarInterface" alias="Core\CachedFoo"/><service id="cached" alias="Core\CachedFoo"/><service id="Core\CachedFoo" class="Core\CachedFoo">'
            . '<tag name="container.decorator" id="cached" inner="old_foo"/></service><service id="old_foo" class="Core\Foo"/>'
            // Symfony writes no tag if the decorated name was an alias already.
            . '<service id="foo" alias="Acme\OuterFoo"/><service id="Acme\OuterFoo" class="Acme\OuterFoo"/><service id="Acme\OuterFoo.inner" class="Core\Foo"/>');

        self::assertSame(['cached', 'foo'], array_keys((new Container("$this->root/" . self::CONTAINER))->chains));
        self::assertSame(['Core\CachedFoo::load' => 'decorator of cached', 'Acme\OuterFoo::load' => 'decorator of foo'],
            $this->notes($this->analyzer()->symbol('Core\Foo::load', 1), 'Core\Foo::load', 'decorated by'));
    }

    public function testDecoratorsThatCannotBeFollowed(): void
    {
        // The last releases of Symfony 5.4 and 6.3 write a tag without "inner".
        $this->container('<service id="foo" alias="Outer"/><service id="Outer" class="Outer"><tag name="container.decorator" id="foo"/></service><service id="old_foo" class="Core\Foo"/>'
            . '<service id="Root" class="Root"/><service id="A" class="A"/><service id="B" class="B"/>'
            . '<service id="Root.inner" alias="A"/><service id="A.inner" alias="B"/><service id="B.inner" alias="A"/>');
        set_time_limit(5);
        try {
            self::assertSame(['foo' => ['Outer'], 'Root' => ['Root', 'A', 'B']], (new Container("$this->root/" . self::CONTAINER))->chains);
        } finally {
            set_time_limit(0);
        }
    }

    /** Shopware 6.4: Symfony 5.4 does not write the tag of decorators. */
    public function testDecoratorsWithoutTheirTag(): void
    {
        $this->container('<service id="Core\BarInterface" alias="Acme\OuterFoo"/>' . preg_replace('/<tag name="container.decorator"[^>]*>/', '', self::DECORATED)
            . '<service id="foo.repository" class="Core\CachedFoo"/><service id="foo.repository.inner" class="Core\Repository"/><service id=".gone.inner" class="Core\Foo"/>'
            // Without a tag, a decorator with its own name for the wrapped service is not known.
            . '<service id="bar" alias="Acme\Bar"/><service id="Acme\Bar" class="Acme\Bar"><argument type="service" id="old_bar"/></service><service id="old_bar" class="Core\Bar"/>');
        $this->write('vendor/shopware/core/Repository.php', '<?php namespace Core; class Repository { public function load() {} }');

        $this->testDecoratorsOfAChangedMethodInTheOrderInWhichTheyRun();
        $graph = $this->analyzer()->symbol('Core\Repository::load', 1);
        self::assertSame(['foo.repository', 'Core\Foo'], array_keys((new Container("$this->root/" . self::CONTAINER))->chains));
        self::assertSame(['Core\CachedFoo::load' => 'decorator of foo.repository'], $this->notes($graph, 'Core\Repository::load', 'decorated by'));
        $graph = $this->analyzer()->symbol('Acme\OuterFoo::load', 1);
        self::assertSame(['Core\Foo::load' => 'decorator of Core\Foo'], $this->notes($graph, 'Acme\OuterFoo::load', 'changes result of'));
    }

    public function testDecoratorsOfAChangedMethodInTheOrderInWhichTheyRun(): void
    {
        $graph = $this->analyzer()->symbol('Core\Foo::load', 1);
        self::assertSame([
            'Acme\OuterFoo::load' => 'decorator of Core\Foo, runs 1 of 2',
            'Core\CachedFoo::load' => 'decorator of Core\Foo, runs 2 of 2',
        ], $this->notes($graph, 'Core\Foo::load', 'decorated by'));
        self::assertSame('decorator', $graph->nodes['Acme\OuterFoo::load']['kind']);

        // The inner decorator is wrapped only by the outer one.
        self::assertSame(['Acme\OuterFoo::load'], array_keys($this->notes($this->analyzer()->symbol('Core\CachedFoo::load', 1), 'Core\CachedFoo::load', 'decorated by')));
        self::assertSame([], $this->notes($this->analyzer()->symbol('Acme\OuterFoo::load', 1), 'Acme\OuterFoo::load', 'decorated by'));
    }

    public function testAChangedDecoratorChangesTheResultOfTheDecoratedMethod(): void
    {
        $graph = $this->analyzer()->symbol('Acme\OuterFoo::load', 2);

        self::assertSame(['Core\Foo::load' => 'decorator of Core\Foo'], $this->notes($graph, 'Acme\OuterFoo::load', 'changes result of'));
        $this->assertEdge($graph, 'Core\Foo::load', 'called by', 'Core\Caller::run');
    }

    public function testAMethodThatNoDecoratorOverridesIsNotDecorated(): void
    {
        $this->write('vendor/shopware/core/AbstractFoo.php', '<?php namespace Core; abstract class AbstractFoo { abstract public function load(); public function shared() {} }');
        $graph = $this->analyzer()->symbol('Core\AbstractFoo::shared', 1);

        self::assertSame(['Core\AbstractFoo::shared'], array_keys($graph->nodes));
        self::assertSame([], $graph->edges);
    }

    public function testTheContainerTellsWhichCallersAreCertain(): void
    {
        // The caller gets the outer decorator, and each decorator gets the next one.
        self::assertTrue($this->certain('Acme\OuterFoo::load', 'Core\Caller::run'));
        self::assertFalse($this->certain('Core\Foo::load', 'Core\Caller::run'));
        self::assertTrue($this->certain('Core\Foo::load', 'Core\CachedFoo::load'));
        self::assertFalse($this->certain('Core\Foo::load', 'Acme\OuterFoo::load'));

        // Two parameters of the same type: the call can use either of them.
        $this->write('vendor/shopware/core/Caller.php', '<?php namespace Core; class Caller { public function __construct(private AbstractFoo $foo, private AbstractFoo $other) {} '
            . 'public function run() { $this->foo->load(); } }');
        $this->container('<service id="Core\Foo" class="Core\Foo"/><service id="Core\CachedFoo" class="Core\CachedFoo"/>
            <service id="Core\Caller" class="Core\Caller"><argument type="service" id="Core\Foo"/><argument type="service" id="Core\CachedFoo"/></service>');
        self::assertFalse($this->certain('Core\Foo::load', 'Core\Caller::run'));
        $this->container('<service id="Core\Foo" class="Core\Foo"/>
            <service id="Core\Caller" class="Core\Caller"><argument type="service" id="Core\Foo"/><argument type="service" id="Core\Foo"/></service>');
        self::assertTrue($this->certain('Core\Foo::load', 'Core\Caller::run'));

        // The container does not say what the other parameter gets: null, an iterator or a factory.
        $this->container('<service id="Core\Foo" class="Core\Foo"/>
            <service id="Core\Caller" class="Core\Caller"><argument type="service" id="Core\Foo"/><argument type="string">x</argument></service>');
        self::assertFalse($this->certain('Core\Foo::load', 'Core\Caller::run'));
        // A parameter of a class below the type of the call takes its own argument.
        $this->write('vendor/shopware/core/Caller.php', '<?php namespace Core; class Caller { public function __construct(private ?AbstractFoo $foo, private Foo $other) {} '
            . 'public function run() { $this->foo->load(); } }');
        $this->container('<service id="Core\Foo" class="Core\Foo"/>
            <service id="Core\Caller" class="Core\Caller"><argument type="constant">null</argument><argument type="service" id="Core\Foo"/></service>');
        self::assertFalse($this->certain('Core\Foo::load', 'Core\Caller::run'));
        // Two types of one parameter need one argument.
        $this->write('vendor/shopware/core/Caller.php', '<?php namespace Core; class Caller { public function __construct(private AbstractFoo|Foo $foo) {} '
            . 'public function run() { $this->foo->load(); } }');
        $this->container('<service id="Core\Foo" class="Core\Foo"/><service id="Core\Caller" class="Core\Caller"><argument type="service" id="Core\Foo"/></service>');
        self::assertTrue($this->certain('Core\Foo::load', 'Core\Caller::run'));
        $this->write('vendor/shopware/core/Caller.php', '<?php namespace Core; class Caller { public function __construct(private AbstractFoo $foo) {} '
            . 'public function run() { $this->foo->load(); } }');

        // A service without a name of its own is described inside the argument.
        $inline = static fn(string $class): string => "<argument type=\"service\"><service class=\"Core\\$class\"/></argument>";
        $this->container('<service id="Core\Caller" class="Core\Caller">' . $inline('Foo') . '</service><service id="other" class="Other">' . $inline('CachedFoo') . '</service>');
        self::assertTrue($this->certain('Core\Foo::load', 'Core\Caller::run'));
        self::assertFalse($this->certain('Core\CachedFoo::load', 'Core\Caller::run'));

        // The method gets its own object, not the one that the container gave to the constructor.
        $this->write('vendor/shopware/core/Caller.php', '<?php namespace Core; class Caller { public function __construct(private Foo $foo) {} '
            . 'public function run(AbstractFoo $other) { $other->load(); } }');
        self::assertFalse($this->certain('Core\Foo::load', 'Core\Caller::run'));
    }

    public function testAnEventWithItsListenersAndPriorities(): void
    {
        $this->listeners();
        foreach (['created', 'variable'] as $method) {
            $graph = $this->analyzer()->symbol("Core\\Loader::$method", 1);
            $this->assertEdge($graph, "Core\\Loader::$method", 'dispatches', 'event:Core\Event\Loaded');
            self::assertSame(['Acme\Listener::second' => 'priority 10', 'Acme\Listener::first' => 'priority -5'],
                $this->notes($graph, 'event:Core\Event\Loaded', 'observed by'));
            self::assertSame('observer', $graph->nodes['Acme\Listener::first']['kind']);
        }
        self::assertArrayNotHasKey('event:Core\Event\Loaded', $this->analyzer()->symbol('Core\Loader::message', 1)->nodes);

        // With a name of its own the event does not reach the listeners of its class.
        $graph = $this->analyzer()->symbol('Core\Loader::named', 1);
        self::assertSame(['event:Core\Event\Named' => 'under a name that is built at runtime, its listeners are not known'],
            $this->notes($graph, 'Core\Loader::named', 'dispatches'));
        self::assertSame([], $this->notes($graph, 'event:Core\Event\Named', 'observed by'));
    }

    public function testListenersInOtherFormsThanTheOneOfSymfony(): void
    {
        foreach (['Invokable', 'Inline'] as $class) {
            $this->write("custom/plugins/Acme/src/$class.php", "<?php namespace Acme; class $class { public function __invoke() {} }");
        }
        $call = static fn(string $arguments): string => "<call method=\"addListener\">$arguments</call>";
        $event = '<argument>Core\Event\Loaded</argument>';
        $this->container('<service id="alias" alias="Acme\Listener"/><service id="Acme\Listener" class="Acme\Listener"/><service id="Acme\Invokable" class="Acme\Invokable"/>'
            . '<service id="dispatcher" class="Dispatcher">'
            . $call("$event<argument type=\"collection\"><argument type=\"service_closure\" id=\"alias\"/><argument>first</argument></argument><argument>3</argument>")
            . $call("$event<argument type=\"service\" id=\"Acme\Invokable\"/><argument>2</argument>")
            . $call("$event<argument type=\"service\"><service class=\"Acme\Inline\"/></argument><argument>1</argument>")
            . $call("$event<argument>a_function</argument>")
            . $call('<argument type="service" id="Acme\Listener"/>') . $call("$event<argument type=\"collection\"/>") . '</service>');

        self::assertSame(['Acme\Listener::first' => 'priority 3', 'Acme\Invokable::__invoke' => 'priority 2', 'Acme\Inline::__invoke' => 'priority 1'],
            $this->notes($this->analyzer()->symbol('Core\Loader::created', 1), 'event:Core\Event\Loaded', 'observed by'));
    }

    public function testAnEventThatIsCreatedInAnotherFileIsDispatchedHere(): void
    {
        $this->listeners();
        $this->write('vendor/shopware/core/Factory.php', '<?php namespace Core; use Core\Event\Loaded; class Factory { public function create(): Loaded { return new Loaded(); } }');
        $this->write('vendor/shopware/core/Repository.php', '<?php namespace Core; use Psr\EventDispatcher\EventDispatcherInterface; '
            . 'class Repository { public function __construct(private Factory $factory, private EventDispatcherInterface $events) {} '
            . 'public function read() { $this->events->dispatch($this->factory->create()); } }');
        $graph = $this->analyzer()->symbol('Acme\Listener::first', 1);

        $this->assertEdge($graph, 'event:Core\Event\Loaded', 'dispatched by', 'Core\Repository::read');
    }

    public function testAnEventWithAFixedName(): void
    {
        $this->listeners();
        $this->write('vendor/shopware/core/Names.php', '<?php namespace Core; class Names extends BaseNames { public const WRITTEN = "foo.written"; const string OWN = \'foo.own\'; const BUILT = self::class . ".built", EVENT = Event\Loaded::class; const NUMBER = 1; }');
        $this->write('vendor/shopware/core/BaseNames.php', '<?php namespace Core; class BaseNames { const BASE = \'foo.base\'; }');
        $this->write('vendor/shopware/core/Fixed.php', <<<'PHP'
            <?php
            namespace Core; use Core\Event\{Loaded, Named}; use Psr\EventDispatcher\EventDispatcherInterface;
            class Fixed { public function __construct(private EventDispatcherInterface $events) {}
                public function text() { $this->events->dispatch(new Named(), 'foo.written'); }
                public function constant() { $this->events->dispatch (unknown(), Names::WRITTEN); }
                public function typed() { $this->events->dispatch(new Named(), Names::OWN); }
                public function inherited() { $this->events->dispatch(new Named(), Names::BASE); }
                public function byClass() { $this->events->dispatch(new Named(), Loaded::class); }
                public function built() { $this->events->dispatch(new Named(), Names::BUILT); }
                public function event() { $this->events->dispatch(new Named(), Names::EVENT); }
                public function missing() { $this->events->dispatch(new Named(), Names::MISSING); }
                public function number() { $this->events->dispatch(new Named(), Names::NUMBER); }
            }
            PHP);
        $events = fn(string $method): array => $this->notes($this->analyzer()->symbol("Core\\Fixed::$method", 1), "Core\\Fixed::$method", 'dispatches');
        foreach (['text' => 'foo.written', 'constant' => 'foo.written', 'typed' => 'foo.own', 'inherited' => 'foo.base', 'byClass' => 'Core\Event\Loaded',
            'built' => 'Core\Names.built', 'event' => 'Core\Event\Loaded'] as $method => $event) {
            self::assertSame(["event:$event" => null], $events($method));
        }
        foreach (['missing', 'number'] as $method) {
            self::assertSame(['event:Core\Event\Named' => 'under a name that is built at runtime, its listeners are not known'], $events($method));
        }

        $graph = $this->analyzer()->symbol('Core\Fixed::text', 1);
        self::assertSame(['Acme\Listener::written' => 'priority 0', 'Acme\Listener::second' => 'priority 0'], $this->notes($graph, 'event:foo.written', 'observed by'));
        $graph = $this->analyzer()->symbol('Acme\Listener::written', 1);
        self::assertSame(['Core\Fixed::text', 'Core\Fixed::constant'], array_keys($this->notes($graph, 'event:foo.written', 'dispatched by')));
        self::assertSame([], $this->about('foo.written', $graph));
    }

    public function testACallWithASpaceBeforeTheBracketDispatchesToo(): void
    {
        $this->listeners();
        $this->write('vendor/shopware/core/Spaced.php', '<?php namespace Core; use Psr\EventDispatcher\EventDispatcherInterface; class Spaced { '
            . 'public function __construct(private EventDispatcherInterface $events) {} public function run() { $this->events->Dispatch (new Event\Loaded()); } }');

        $this->assertEdge($this->analyzer()->symbol('Acme\Listener::first', 1), 'event:Core\Event\Loaded', 'dispatched by', 'Core\Spaced::run');
    }

    public function testAChangedListenerWithItsEventAndTheMethodsThatDispatchIt(): void
    {
        $this->listeners();
        $graph = $this->analyzer()->symbol('Acme\Listener::first', 1);
        self::assertSame(['event:Core\Event\Named' => 'priority 0', 'event:Core\Event\Loaded' => 'priority -5'], $this->notes($graph, 'Acme\Listener::first', 'runs on'));
        self::assertSame(['Core\Loader::created', 'Core\Loader::variable'], array_keys($this->notes($graph, 'event:Core\Event\Loaded', 'dispatched by')));
        self::assertSame([], $this->notes($graph, 'event:Core\Event\Named', 'dispatched by'));

        $graph = $this->analyzer()->symbol('Acme\Listener::written', 1);
        self::assertSame(['event:foo.written' => 'priority 0'], $this->notes($graph, 'Acme\Listener::written', 'runs on'));
        self::assertContains('What dispatches the event foo.written is not known: its name is built at runtime.', $graph->warnings);

        // Two listeners of one event.
        self::assertCount(1, $this->about('foo.written', $this->analyzer()->symbol('Acme\Listener', 1)));
    }

    public function testMessagesScheduledTasksAndCommandsAreWaysIntoTheCode(): void
    {
        $task = 'Shopware\Core\Framework\MessageQueue\ScheduledTask';
        $old = 'Shopware\Core\Framework\MessageQueue\Handler';
        $files = [
            'composer.json' => '{"autoload": {"psr-4": {"Shopware\\\\Core\\\\Framework\\\\MessageQueue\\\\": "queue/", "App\\\\": "app/"}}}',
            'queue/ScheduledTask/ScheduledTask.php' => "<?php namespace $task; abstract class ScheduledTask {}",
            'queue/ScheduledTask/ScheduledTaskHandler.php' => "<?php namespace $task; abstract class ScheduledTaskHandler { public function __invoke(\$task) { \$this->run(); } abstract public function run(); }",
            'queue/Handler/AbstractMessageHandler.php' => "<?php namespace $old; abstract class AbstractMessageHandler { public function __invoke(\$message) { \$this->handle(\$message); } abstract public function handle(\$message); }",
            'app/Clean.php' => "<?php namespace App; class Clean extends \\$task\\ScheduledTask {}",
            'app/CleanHandler.php' => "<?php namespace App; class CleanHandler extends \\$task\\ScheduledTaskHandler { public function run() {} }",
            'app/OldHandler.php' => "<?php namespace App; class OldHandler extends \\$old\\AbstractMessageHandler { public function handle(\$message) {} }",
            'app/Handler.php' => '<?php namespace App; class Handler { public function __invoke(Mail $mail) {} public function other(Sms $sms) {} public function older(Fax $fax) {} public function helper() {} }',
            'app/Invokable.php' => '<?php namespace App; class Invokable { public function __invoke() {} }',
            'app/Wrapped.php' => '<?php namespace App; class Wrapped { public function __invoke() {} }',
            'app/Command.php' => '<?php namespace App; class Command { protected function execute() {} public function helper() {} }',
        ];
        foreach ($files as $path => $content) {
            $this->write($path, $content);
        }
        $service = static fn(string $class): string => "<service id=\"$class\" class=\"$class\"/>";
        $descriptor = static fn(string $id, string $service, string $options = ''): string => "<service id=\"$id\" class=\"Symfony\Component\Messenger\Handler\HandlerDescriptor\">"
            . "<argument type=\"service\" id=\"$service\"/><argument type=\"collection\">$options</argument></service>";
        $wrapper = static fn(string $id, string $class, string $method): string => "<service id=\"$id\" class=\"$class\"><argument type=\"collection\">"
            . "<argument type=\"service\" id=\"alias\"/><argument>$method</argument></argument><factory class=\"Closure\" method=\"fromCallable\"/></service>";
        $handled = static fn(string $message, string ...$ids): string => "<argument key=\"$message\" type=\"iterator\">"
            . implode('', array_map(static fn($id) => "<argument type=\"service\" id=\"$id\"/>", $ids)) . '</argument>';
        $this->container($service('App\CleanHandler') . $service('App\OldHandler') . $service('App\Handler') . $service('App\Command') . '<service id="alias" alias="App\Handler"/>'
            . $descriptor('d1', 'App\CleanHandler') . $descriptor('d2', 'App\OldHandler') . $descriptor('d3', 'alias')
            // Symfony wraps every method other than __invoke. Its class was "callable" before Symfony 6.
            . $descriptor('d4', '.messenger.method_on_object_wrapper.a', '<argument key="method">other</argument>') . $wrapper('.messenger.method_on_object_wrapper.a', 'Closure', 'other')
            . $descriptor('d5', '.messenger.method_on_object_wrapper.b', '<argument key="method">older</argument>') . $wrapper('.messenger.method_on_object_wrapper.b', 'callable', 'older')
            . '<service id="locator" class="Symfony\Component\Messenger\Handler\HandlersLocator"><argument type="collection">'
            . $handled('App\Clean', 'd1') . $handled('App\Mail', 'd2', 'd3') . $handled('App\Sms', 'd4') . $handled('App\Fax', 'd5') . '</argument></service>'
            . '<service id="console.command_loader" class="Symfony\Component\Console\CommandLoader\ContainerCommandLoader"><argument type="service" id="x"/>'
            . '<argument type="collection"><argument key="app:run">App\Command</argument><argument key="app:alias">App\Command</argument>'
            . '<argument key="app:invoke">App\Invokable</argument><argument key="app:wrapped">App\Wrapped.command</argument></argument></service>'
            . $service('App\Invokable') . $service('App\Wrapped') . '<service id="App\Wrapped.command" class="Symfony\Component\Console\Command\Command">'
            . '<call method="setCode"><argument type="service" id="App\Wrapped"/></call></service>');

        $entries = fn(string $id): array => $this->analyzer()->symbol($id, 1)->nodes[$id]['entry'];
        self::assertSame(['scheduled task: App\Clean'], $entries('App\CleanHandler::run'));
        self::assertSame(['message: App\Mail'], $entries('App\OldHandler::handle'));
        self::assertSame(['message: App\Mail'], $entries('App\Handler::__invoke'));
        self::assertSame(['message: App\Sms'], $entries('App\Handler::other'));
        self::assertSame(['message: App\Fax'], $entries('App\Handler::older'));
        self::assertSame(['command: app:run', 'command: app:alias'], $entries('App\Command::execute'));
        self::assertSame(['command: app:invoke'], $entries('App\Invokable::__invoke'));
        self::assertSame(['command: app:wrapped'], $entries('App\Wrapped::__invoke'));
        // The same method of the base class runs for every task: it does not say which one.
        foreach (['App\Handler::helper', 'App\Command::helper', "$task\\ScheduledTaskHandler::__invoke"] as $id) {
            self::assertSame([], $entries($id));
        }
    }

    public function testAMissingOrBrokenContainer(): void
    {
        unlink("$this->root/" . self::CONTAINER);
        $graph = $this->analyzer()->symbol('Core\Foo::load', 1);
        $this->assertEdge($graph, 'Core\Foo::load', 'called by', 'Core\Caller::run');
        self::assertContains('Decorators, event listeners, message handlers and console commands are not shown: var/cache has no container of the debug mode. '
            . 'This command creates it: APP_ENV=dev APP_DEBUG=1 bin/console cache:clear', $graph->warnings);

        foreach (['<container><services>', ''] as $broken) {
            $this->write(self::CONTAINER, $broken);
            $graph = $this->analyzer()->symbol('Core\Foo::load', 1);
            $this->assertEdge($graph, 'Core\Foo::load', 'called by', 'Core\Caller::run');
            self::assertContains(self::CONTAINER . ' could not be read: invalid XML', $graph->warnings);
        }
    }

    public function testAContainerThatCannotBeRead(): void
    {
        chmod("$this->root/" . self::CONTAINER, 0);
        if (is_readable("$this->root/" . self::CONTAINER)) {
            self::markTestSkipped('This user can read every file.');
        }
        $output = (string)shell_exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, dirname(__DIR__) . '/bin/shopware-impact-graph',
            'symbol', 'Core\Foo::load', "--path=$this->root"])) . ' 2>&1');
        self::assertStringContainsString('called by Core\Caller::run', $output);
        self::assertStringContainsString('could not be read', $output);
        self::assertStringNotContainsString('Warning', $output);
    }

    public function testTheNewestOfSeveralContainersIsUsed(): void
    {
        self::assertSame([], $this->about('container', $this->analyzer()->symbol('Core\Foo::load')));

        $this->write('var/cache/test_h2/OtherDebugContainer.xml', '<container xmlns="http://symfony.com/schema/dic/services"/>');
        touch("$this->root/var/cache/test_h2/OtherDebugContainer.xml", time() - 100);
        $graph = $this->analyzer()->symbol('Core\Foo::load', 1);
        self::assertCount(2, $this->notes($graph, 'Core\Foo::load', 'decorated by'));
        self::assertSame(['Decorators, event listeners, message handlers and console commands come from ' . self::CONTAINER . ', the newest container of 2.'], $this->about('newest', $graph));
    }

    public function testAnOldContainer(): void
    {
        $changes = [
            'composer.lock' => '{}',
            'custom/plugins/Acme/src/Resources/config/services.xml' => '<container/>',
            'custom/plugins/Acme/src/Subscriber.php' => '<?php namespace Acme; class Subscriber { public static function getSubscribedEvents(): array { return []; } }',
            'custom/plugins/Acme/src/Attribute.php' => '<?php namespace Acme; #[\Symfony\Component\EventDispatcher\Attribute\AsEventListener] class Attribute {}',
            // The attribute comes after a long one of another kind.
            'custom/plugins/Acme/src/Handler.php' => '<?php namespace Acme; #[DisallowInstantiationInIntegrationTests] #[AsMessageHandler] class Handler {}',
        ];
        foreach ($changes as $path => $content) {
            $this->write($path, $content);
            touch("$this->root/$path", time() + 100);
            self::assertSame(["$path is newer than the container of Shopware. Decorators, event listeners, message handlers and console commands can be outdated."],
                $this->about('outdated', $this->analyzer()->symbol('Core\Foo::load')));
            touch("$this->root/$path", time() - 100);
        }
        // Other code, tests and plugins that are not active do not change the container.
        $this->write('custom/plugins/Acme/tests/Subscriber.php', $changes['custom/plugins/Acme/src/Subscriber.php']);
        $this->write('custom/plugins/Off/src/Resources/config/services.xml', '<container/>');
        foreach (['Acme/src/Listener.php', 'Acme/tests/Subscriber.php', 'Off/src/Resources/config/services.xml'] as $path) {
            touch("$this->root/custom/plugins/$path", time() + 100);
        }
        self::assertSame([], $this->about('outdated', $this->analyzer()->symbol('Core\Foo::load')));
    }

    public function testAPluginThatIsNotActive(): void
    {
        self::assertSame(['The plugin custom/plugins/Off has no service in the container, so it is not active. Its decorators, event listeners, message handlers and console commands are not shown.'],
            $this->about('not active', $this->analyzer()->symbol('Off\Service::run')));
        self::assertSame([], $this->about('not active', $this->analyzer()->symbol('Acme\OuterFoo::load')));
        self::assertSame([], $this->about('not active', $this->analyzer()->symbol('Core\Foo::load')));
    }

    private function listeners(): void
    {
        $listener = static fn(string $event, string $method, int $priority): string => "<call method=\"addListener\"><argument>$event</argument>"
            . "<argument type=\"collection\"><argument type=\"service_closure\" id=\"Acme\\Listener\"/><argument>$method</argument></argument><argument>$priority</argument></call>";
        $this->container('<service id="Acme\Listener" class="Acme\Listener"/><service id="event_dispatcher" alias="debug.event_dispatcher"/>'
            . '<service id="debug.event_dispatcher" class="Dispatcher">' . $listener('Core\Event\Loaded', 'first', -5)
            . $listener('Core\Event\Loaded', 'second', 10) . $listener('Core\Event\Named', 'first', 0) . $listener('foo.written', 'written', 0)
            . $listener('foo.written', 'second', 0) . '</service>');
    }

    private function container(string $services): void
    {
        $this->write(self::CONTAINER, '<?xml version="1.0" encoding="utf-8"?><container xmlns="http://symfony.com/schema/dic/services"><services>' . $services . '</services></container>');
    }

    private function certain(string $target, string $caller): bool
    {
        return $this->analyzer()->symbol($target, 1)->edges["$target|$caller|called by"]['certain'];
    }

    /** @return array<string, ?string> other end of the relation => note */
    private function notes(Graph $graph, string $from, string $relation): array
    {
        return array_column(array_filter($graph->edges, static fn($e) => $e['from'] === $from && $e['relation'] === $relation), 'note', 'to');
    }

    /** @return list<string> */
    private function about(string $word, Graph $graph): array
    {
        return array_values(array_filter($graph->warnings, static fn($warning) => str_contains($warning, $word)));
    }

    private function analyzer(): Analyzer
    {
        return new Analyzer(new Project($this->root));
    }
}
