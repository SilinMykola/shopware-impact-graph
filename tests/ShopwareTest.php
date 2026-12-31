<?php
declare(strict_types=1);

namespace ImpactGraph\Tests;

use ImpactGraph\{Analyzer, Git, Graph, TextRenderer};
use ImpactGraph\Shopware\Project;
use PHPUnit\Framework\TestCase;

final class ShopwareTest extends TestCase
{
    use Shop;

    private const LOAD = 'Shopware\Core\Content\Foo::load';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/impact-shopware-' . bin2hex(random_bytes(6));
        $caller = static fn(string $namespace, string $type = 'Foo'): string => "namespace $namespace; use Shopware\\Core\\Content\\$type; "
            . "class Caller { public function __construct(private $type \$foo) {}\npublic function run() { return \$this->foo->load(); } }";
        $package = static fn(string $name, string $type, array $psr4, array $require = []): array
            => ['name' => $name, 'type' => $type, 'install-path' => "../$name", 'autoload' => ['psr-4' => $psr4], 'require' => $require];
        $files = [
            'bin/console' => '',
            'composer.json' => '{"autoload": {"psr-4": {"App\\\\": "src/"}}}',
            'vendor/composer/installed.json' => json_encode(['packages' => [
                $package('shopware/core', 'library', ['Shopware\\Core\\' => '']),
                $package('swag/linked', 'shopware-platform-plugin', ['Swag\\Linked\\' => 'src/']),
                $package('swag/market', 'shopware-platform-plugin', ['Swag\\Market\\' => 'src/']),
                $package('acme/bundle', 'symfony-bundle', ['Acme\\Bundle\\' => ''], ['shopware/core' => '*']),
                $package('acme/library', 'library', ['Acme\\Library\\' => '']),
            ]]),
            'vendor/shopware/core/Content/AbstractFoo.php' => 'namespace Shopware\Core\Content; abstract class AbstractFoo { abstract public function load(); }',
            'vendor/shopware/core/Content/Foo.php' => 'namespace Shopware\Core\Content; class Foo extends AbstractFoo { public function load() { return 1; } }',
            'vendor/shopware/core/Content/Caller.php' => $caller('Shopware\Core\Content'),
            'vendor/shopware/core/Test/FooTest.php' => 'namespace Shopware\Core\Test; use Shopware\Core\Content\Foo; class FooTest { public function testLoad() { (new Foo())->load(); } }',
            'vendor/swag/market/src/Caller.php' => $caller('Swag\Market'),
            'vendor/acme/bundle/Caller.php' => $caller('Acme\Bundle'),
            'vendor/acme/library/Caller.php' => $caller('Acme\Library'),
            'src/Caller.php' => $caller('App'),
            'custom/plugins/AcmePlugin/composer.json' => '{"type": "shopware-platform-plugin", "autoload": {"psr-4": {"Acme\\\\Plugin\\\\": "src/"}}}',
            'custom/plugins/AcmePlugin/src/Caller.php' => $caller('Acme\Plugin', 'AbstractFoo'),
            'custom/plugins/AcmePlugin/src/Service.php' => 'namespace Acme\Plugin; class Service { public function start(Caller $caller) { return $caller->run(); } }',
            'custom/plugins/AcmePlugin/vendor/acme/copy/Caller.php' => $caller('Acme\Copy'),
            'custom/plugins/SwagLinked/composer.json' => '{"autoload": {"psr-4": {"Swag\\\\Linked\\\\": "src/"}}}',
            'custom/plugins/SwagLinked/src/Caller.php' => $caller('Swag\Linked'),
            'custom/static-plugins/Local/composer.json' => '{"autoload": {"psr-4": {"Local\\\\": ["src/"]}}}',
            'custom/static-plugins/Local/src/Caller.php' => $caller('Local'),
        ];
        foreach ($files as $path => $content) {
            $this->write($path, (str_ends_with($path, '.php') ? "<?php\n" : '') . $content);
        }
        symlink('../../custom/plugins/SwagLinked', "$this->root/vendor/swag/linked");
        $this->git('init', '-q');
        $this->commit();
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root) . ' ' . escapeshellarg("$this->root-outside") . ' ' . escapeshellarg("$this->root-link"));
    }

    public function testTheShopIsTheNearestOne(): void
    {
        $root = (string)realpath($this->root);
        self::assertSame($root, Project::find("$this->root/custom/plugins/AcmePlugin/src"));

        // A plugin can have its own copy of the core for static analysis. It is not a shop.
        $this->write('custom/plugins/AcmePlugin/vendor/shopware/core/composer.json', '{}');
        self::assertSame($root, Project::find("$this->root/custom/plugins/AcmePlugin/src"));

        $this->write('other/vendor/shopware/core/composer.json', '{}');
        $this->write('other/bin/console', '');
        self::assertSame("$root/other", Project::find("$this->root/other/vendor"));
    }

    public function testAProjectOfAnotherPlatformIsNotFound(): void
    {
        $magento = "$this->root-outside";
        mkdir("$magento/app/etc", 0777, true);
        touch("$magento/app/etc/di.xml");
        $this->expectExceptionMessage("No Shopware project found at or above: $magento");
        Project::find($magento);
    }

    public function testAPathInsideALinkedPluginBelongsToTheShopWithTheLink(): void
    {
        $shop = (string)realpath($this->root);
        mkdir("$this->root-outside/custom/plugins", 0777, true);
        rename("$this->root/custom/plugins/AcmePlugin", "$this->root-outside/custom/plugins/AcmePlugin");
        symlink("$this->root-outside/custom/plugins/AcmePlugin", "$this->root/custom/plugins/AcmePlugin");
        $plugin = "$this->root/custom/plugins/AcmePlugin";
        self::assertSame($shop, Project::find("$plugin/src"));
        self::assertSame($shop, Project::find("$this->root/none/../custom/./plugins/AcmePlugin/"));

        // The folder of the plugin is in another shop.
        mkdir("$this->root-outside/vendor/shopware/core", 0777, true);
        mkdir("$this->root-outside/bin");
        touch("$this->root-outside/bin/console");
        self::assertSame($shop, Project::find("$plugin/src"));

        // A link from outside into a shop.
        symlink("$this->root/src", "$this->root-link");
        self::assertSame($shop, Project::find("$this->root-link"));

        $directory = (string)getcwd();
        chdir("$this->root/bin");
        try {
            self::assertSame($shop, Project::find('../custom/plugins/AcmePlugin/src'));
            $this->expectExceptionMessage('No Shopware project found at or above: ../../none');
            Project::find('../../none');
        } finally {
            chdir($directory);
        }
    }

    public function testCallersInTheCoreInPackagesAndInPlugins(): void
    {
        $graph = $this->analyzer()->symbol(self::LOAD, 1);
        $callers = [];
        foreach ($graph->edges as $edge) {
            $callers[$edge['to']] = [$edge['file'], $edge['certain']];
        }
        ksort($callers);
        self::assertSame([
            'Acme\Bundle\Caller::run' => ['vendor/acme/bundle/Caller.php', true],
            'Acme\Plugin\Caller::run' => ['custom/plugins/AcmePlugin/src/Caller.php', false],
            'App\Caller::run' => ['src/Caller.php', true],
            'Local\Caller::run' => ['custom/static-plugins/Local/src/Caller.php', true],
            'Shopware\Core\Content\Caller::run' => ['vendor/shopware/core/Content/Caller.php', true],
            'Shopware\Core\Test\FooTest::testLoad' => ['vendor/shopware/core/Test/FooTest.php', true],
            'Swag\Linked\Caller::run' => ['custom/plugins/SwagLinked/src/Caller.php', true],
            'Swag\Market\Caller::run' => ['vendor/swag/market/src/Caller.php', true],
        ], $callers);
        self::assertSame('test', $graph->nodes['Shopware\Core\Test\FooTest::testLoad']['kind']);
        $files = array_map('realpath', (new Project($this->root))->files());
        self::assertSame(array_unique($files), $files);
    }

    public function testAPluginBehindALinkIsNamedByItsPlaceInTheShop(): void
    {
        rename("$this->root/custom/plugins/AcmePlugin", "$this->root-outside");
        symlink("$this->root-outside", "$this->root/custom/plugins/AcmePlugin");
        $graph = $this->analyzer()->symbol('Acme\Plugin\Caller::run', 1);

        self::assertSame('custom/plugins/AcmePlugin/src/Caller.php', $graph->nodes['Acme\Plugin\Caller::run']['file']);
        $this->assertEdge($graph, 'Acme\Plugin\Caller::run', 'called by', 'Acme\Plugin\Service::start');
    }

    public function testDiffNamesMethodsAndFilesThatAreNotFollowed(): void
    {
        $plugin = 'custom/plugins/AcmePlugin/src';
        $this->write("$plugin/Caller.php", str_replace('return $this', 'return 1 + $this', (string)file_get_contents("$this->root/$plugin/Caller.php")));
        $this->write("$plugin/DependencyInjection/Pass.php", "<?php\nnamespace Acme\\Plugin\\DependencyInjection; class Pass { public function process() {} }");
        $this->write("$plugin/DependencyInjection/services.php", "<?php\nreturn static function (\$container) {};");
        $this->write("$plugin/Resources/config/services.xml", '<container/>');
        $this->write("$plugin/Resources/config/routes.yaml", 'a: 1');
        $this->write("$plugin/Resources/views/page.html.twig", '{{ a }}');
        $this->write("$plugin/functions.php", "<?php\n");
        $this->git('add', '-A');
        $graph = $this->analyzer()->diff('HEAD');

        self::assertSame(['Acme\Plugin\Caller::run', 'Acme\Plugin\DependencyInjection\Pass::process'], $this->changed($graph));
        $this->assertEdge($graph, 'Acme\Plugin\Caller::run', 'called by', 'Acme\Plugin\Service::start');
        self::assertSame([
            "$plugin/DependencyInjection/Pass.php: service configuration is not followed",
            "$plugin/DependencyInjection/services.php: service configuration is not followed",
            "$plugin/Resources/config/routes.yaml: service configuration is not followed",
            "$plugin/Resources/config/services.xml: service configuration is not followed",
            "$plugin/Resources/views/page.html.twig: file type is not analysed",
            "$plugin/functions.php: only comments, imports or code outside methods",
        ], $graph->skipped);
        self::assertStringContainsString("## Changed files that are not followed\n- $plugin/DependencyInjection/Pass.php: service", (new TextRenderer())->render($graph));
    }

    public function testAPluginWithItsOwnGitIsComparedInItsGit(): void
    {
        if (!property_exists(Git::class, 'prefix')) {
            self::markTestSkipped('Needs the next version of the engine.');
        }
        $this->write('.gitignore', '/custom/plugins/AcmePlugin');
        $this->git('rm', '-rq', '--cached', 'custom/plugins/AcmePlugin');
        $this->commit();
        $plugin = "$this->root/custom/plugins/AcmePlugin";
        [$root, $this->root] = [$this->root, $plugin];
        $this->git('init', '-q');
        $this->commit();
        $this->git('branch', 'base');
        $this->root = $root;
        foreach (['custom/plugins/AcmePlugin/src/Caller.php', 'src/Caller.php'] as $file) {
            $this->write($file, str_replace('return $this', 'return 1 + $this', (string)file_get_contents("$root/$file")));
        }
        [$code, $report] = $this->command('diff base', "$plugin/src");
        self::assertSame(0, $code);
        self::assertStringStartsWith('# Changes in custom/plugins/AcmePlugin since ', $report);
        self::assertStringContainsString('## Changed: Acme\Plugin\Caller::run (custom/plugins/AcmePlugin/src/Caller.php:', $report);
        self::assertStringContainsString('- called by Acme\Plugin\Service::start (custom/plugins/AcmePlugin/src/Service.php:', $report);
        self::assertStringNotContainsString('App\Caller', $report);

        [, $report] = $this->command('diff');
        self::assertStringStartsWith('# Changes since ', $report);
        self::assertStringContainsString('their changes are not in this report: custom/plugins/AcmePlugin. Start in one of them', $report);
        self::assertStringContainsString('## Changed: App\Caller::run', $report);
    }

    public function testARouteWithAPathFromConstants(): void
    {
        $this->write('src/Paths.php', "<?php namespace App; class Paths { public const PREVIEW = self::BLOG . 'preview/'; private const BLOG = '/blog/'; }");
        $this->write('src/Constant.php', <<<'PHP'
            <?php
            namespace App; use Shopware\Core\Content\Foo; use Symfony\Component\Routing\Attribute\Route;
            #[Route(self::PREFIX, methods: ['GET'])]
            class Constant { private const PREFIX = '/shop'; public function __construct(private Foo $foo) {}
                #[Route(path: Paths::PREVIEW . '{id}')]
                public function preview() { $this->foo->load(); }
                #[Route(['de' => self::PREFIX, 'en' => '/en'])]
                public function both() { $this->foo->load(); }
                #[Route(Paths::MISSING)]
                public function missing() { $this->foo->load(); }
            }
            PHP);
        $nodes = $this->analyzer()->symbol(self::LOAD, 1)->nodes;

        self::assertSame(['route: GET /shop/blog/preview/{id}'], $nodes['App\Constant::preview']['entry']);
        self::assertSame(['route: GET /shop/shop', 'route: GET /shop/en'], $nodes['App\Constant::both']['entry']);
        self::assertSame([], $nodes['App\Constant::missing']['entry']);
    }

    public function testRoutesAreWaysIntoTheCode(): void
    {
        $this->write('src/Controller.php', <<<'PHP'
            <?php
            namespace App; use Shopware\Core\Content\Foo; use Symfony\Component\HttpFoundation\Request; use Symfony\Component\Routing\Attribute\Route;
            #[Route(path: 'api/', defaults: ['_routeScope' => ['api']])]
            class Controller { public function __construct(private Foo $foo) {}
                #[Other('/other')] #[Route(path: 'one', name: 'a.one', methods: ['GET', Request::METHOD_POST])]
                public function one() { $this->foo->load(); }
                #[Route('two/{id}', name: 'a.two')] #[Route(['de' => 'zwei', 'en' => 'deux'], methods: 'PUT')]
                public function two() { $this->foo->load(); }
                public function none() { $this->foo->load(); }
            }
            PHP);
        $this->write('src/Old.php', <<<'PHP'
            <?php
            namespace App; use Shopware\Core\Content\Foo; use Symfony\Component\Routing\Annotation\Route;
            /** @RouteScope(scopes={"store-api"}) */
            class Old { public function __construct(private Foo $foo) {}
                /**
                 * @OA\Post(path="/wrong")
                 * @Route("/store-api/{id}", name="old.load", requirements={"id"="(a|b)"},
                 *     methods={"GET", "POST"})
                 */
                public function load() { $this->foo->load(); }
                /** @Route(name="old.named", path="/named") */
                public function named() { $this->foo->load(); }
            }
            /** @Route("/prefix", defaults={"a"="b"}) */
            class Prefixed { public function __construct(private Foo $foo) {}
                /** @Route("/below") */
                public function below() { $this->foo->load(); }
            }
            PHP);
        $this->write('src/Other.php', <<<'PHP'
            <?php
            namespace App; use Shopware\Core\Content\Foo; use Symfony\Component\Routing\Attribute\Route as Endpoint;
            #[Endpoint('/ping', methods: ['GET'])]
            class Invokable { public function __construct(private Foo $foo) {}
                public function __invoke() { $this->foo->load(); }
                public function none() { $this->foo->load(); }
            }
            #[Endpoint('/items', methods: ['GET'])]
            class Items { public function __construct(private Foo $foo) {}
                #[Endpoint(name: 'items')]
                public function all() { $this->foo->load(); }
                #[Endpoint(null)]
                public function same() { $this->foo->load(); }
                #[Endpoint('/new', null, [], [], [], null, ['POST'])]
                public function add() { $this->foo->load(); }
                #[Endpoint(self::PATH)]
                public function unknown() { $this->foo->load(); }
                public function __invoke() { $this->foo->load(); }
            }
            PHP);
        $graph = $this->analyzer()->symbol(self::LOAD, 1);

        self::assertSame(['route: GET /ping'], $graph->nodes['App\Invokable::__invoke']['entry']);
        self::assertSame([], $graph->nodes['App\Invokable::none']['entry']);
        self::assertSame(['route: GET /items'], $graph->nodes['App\Items::all']['entry']);
        self::assertSame(['route: GET /items'], $graph->nodes['App\Items::same']['entry']);
        self::assertSame(['route: GET|POST /items/new'], $graph->nodes['App\Items::add']['entry']);
        self::assertSame([], $graph->nodes['App\Items::unknown']['entry']);
        // Only a class without other routes gives its own route to __invoke.
        self::assertSame([], $graph->nodes['App\Items::__invoke']['entry']);
        self::assertSame(['route: GET|POST /api/one'], $graph->nodes['App\Controller::one']['entry']);
        self::assertSame(['route: /api/two/{id}', 'route: PUT /api/zwei', 'route: PUT /api/deux'], $graph->nodes['App\Controller::two']['entry']);
        self::assertSame([], $graph->nodes['App\Controller::none']['entry']);
        self::assertSame(['route: GET|POST /store-api/{id}'], $graph->nodes['App\Old::load']['entry']);
        self::assertSame(['route: /named'], $graph->nodes['App\Old::named']['entry']);
        self::assertSame(['route: /prefix/below'], $graph->nodes['App\Prefixed::below']['entry']);
        self::assertContains(['label' => 'route: GET|POST /api/one', 'node' => 'App\Controller::one'], $graph->check['entryPoints']);
    }

    public function testTestsWithTheNearestConfiguration(): void
    {
        $plugin = 'custom/plugins/AcmePlugin';
        $shop = new Project($this->root);
        self::assertSame(['phpunit', null], $shop->testCommand("$plugin/tests/Unit/FooTest.php"));

        $this->write('phpunit.xml.dist', '');
        self::assertSame(['phpunit', "vendor/bin/phpunit -c 'phpunit.xml.dist' '$plugin/tests/Unit/FooTest.php'"], $shop->testCommand("$plugin/tests/Unit/FooTest.php"));
        $this->write("$plugin/phpunit.xml.dist", '');
        self::assertSame(['phpunit', "vendor/bin/phpunit -c '$plugin/phpunit.xml.dist' '$plugin/tests/Unit/FooTest.php'"], $shop->testCommand("$plugin/tests/Unit/FooTest.php"));
        $this->write("$plugin/phpunit.xml", '');
        self::assertSame(['phpunit', "vendor/bin/phpunit -c '$plugin/phpunit.xml' '$plugin/tests/Unit/FooTest.php'"], $shop->testCommand("$plugin/tests/Unit/FooTest.php"));

        $report = (new TextRenderer())->render($this->analyzer()->symbol(self::LOAD, 1));
        self::assertStringContainsString("Tests that reach it, to run from the root of the project:\n- phpunit: vendor/bin/phpunit -c 'phpunit.xml.dist' 'vendor/shopware/core/Test/FooTest.php'\n", $report);
        self::assertStringNotContainsString('Magento', $report);
    }

    public function testDiffAndSymbolAreTheOnlyCommands(): void
    {
        [$code, $help] = $this->command('--help');
        self::assertSame(0, $code);
        self::assertStringStartsWith('Shows what a change affects in a Shopware 6 project.', $help);
        self::assertStringContainsString("\n  impact-graph diff [base] ", $help);
        self::assertStringContainsString("\n  impact-graph symbol Class[::method]\n", $help);
        self::assertDoesNotMatchRegularExpression('/impact-graph (project|module|pr|mcp)|--coverage|--remote|Magento/', $help);
        foreach (['', 'project', 'module Acme', 'pr 1', 'mcp', 'symbol', 'diff HEAD --coverage=x', 'diff --remote=x', 'diff --format=xml'] as $arguments) {
            [$code, $output] = $this->command($arguments);
            self::assertSame(2, $code, $arguments);
            self::assertStringStartsWith($help, $output, $arguments);
        }

        [$code, $output] = $this->command('symbol ' . escapeshellarg(self::LOAD));
        self::assertSame(0, $code);
        self::assertStringContainsString('called by App\Caller::run (src/Caller.php:3)', $output);
        self::assertStringContainsString('Service::start', $output);
        self::assertStringNotContainsString('Service::start', $this->command('symbol ' . escapeshellarg(self::LOAD) . ' --depth=1')[1]);
        $this->write('src/Caller.php', str_replace('run()', 'start()', (string)file_get_contents("$this->root/src/Caller.php")));
        self::assertStringContainsString('App\Caller::start', $this->command('diff --format=markdown')[1]);
    }

    public function testTheShopIsOnlyRead(): void
    {
        $this->write('.gitignore', "/var/*\n");
        $this->write('src/Trap.php', "<?php\nfile_put_contents(__DIR__ . '/trap', '1'); function trap(\$foo) { \$foo->load(); }");
        $this->commit();
        mkdir("$this->root/var");
        $this->analyzer()->symbol(self::LOAD);
        gc_collect_cycles();

        self::assertSame('', (string)shell_exec('git -C ' . escapeshellarg($this->root) . ' status --porcelain'));
        self::assertSame(['impact-graph'], array_values(array_diff(scandir("$this->root/var") ?: [], ['.', '..'])));
    }

    /** @return array{int, string} exit code and output */
    private function command(string $arguments, ?string $path = null): array
    {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/impact-graph') . " $arguments --path="
            . escapeshellarg($path ?? $this->root) . ' 2>&1', $output, $code);
        return [$code, implode("\n", $output)];
    }

    private function analyzer(): Analyzer
    {
        return new Analyzer(new Project($this->root));
    }
}
