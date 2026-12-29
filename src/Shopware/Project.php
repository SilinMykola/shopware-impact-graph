<?php
declare(strict_types=1);

namespace ImpactGraph\Shopware;

use ImpactGraph\{ClassRepository, Graph};

/** A Shopware 6 project: the core, packages for Shopware and plugins, also those that are not active. */
final class Project extends \ImpactGraph\Project
{
    public const NAME = 'Shopware';
    protected const LINKS = 'vendor/*/*,custom/plugins/*,custom/static-plugins/*';

    /** @var list<string> */
    private readonly array $plugins;
    /** @var list<string>|null */
    private ?array $files = null;
    /** @var array<string, string>|null */
    private ?array $outside = null;

    /** @param bool $useIndex read and write the index in var/impact-graph */
    public function __construct(string $root, bool $useIndex = true)
    {
        parent::__construct($root, $useIndex);
        $this->plugins = glob("$this->root/custom/{plugins,static-plugins}/*", GLOB_BRACE | GLOB_ONLYDIR) ?: [];
        foreach ($this->plugins as $directory) {
            // Shopware, not Composer, loads the classes of these plugins.
            $this->addPsr4($this->json("$directory/composer.json")['autoload']['psr-4'] ?? [], $directory);
        }
    }

    /** A plugin with its own copy of the core has no bin/console. */
    public static function isRoot(string $directory): bool
    {
        return is_dir("$directory/vendor/shopware/core") && is_file("$directory/bin/console");
    }

    public function files(): array
    {
        if ($this->files === null) {
            $directories = [];
            foreach (["$this->root/src", ...$this->plugins, ...$this->packagesForShopware()] as $directory) {
                // Composer can install a plugin of this project as a link to its folder.
                if ($real = realpath($directory)) {
                    $directories[$real] = true;
                }
            }
            $this->files = $this->filesIn(array_keys($directories), ['php'], ['node_modules', '.git', 'vendor']);
        }
        return $this->files;
    }

    public function rules(ClassRepository $classes, Graph $graph, array $changes): Rules
    {
        return new Rules($this, $classes, $graph, $changes);
    }

    public function hasDeclarations(string $path): bool
    {
        return false;
    }

    public function declarations(string $path, string $content): array
    {
        return [];
    }

    public function notFollowed(string $path): ?string
    {
        return self::isServiceFile($path) ? 'service configuration is not followed' : null;
    }

    /** @return list<string> containers that Symfony compiled in debug mode, the newest first */
    public function containers(): array
    {
        $files = glob("$this->root/var/cache/*/*DebugContainer.xml") ?: [];
        usort($files, static fn($a, $b) => filemtime($b) <=> filemtime($a));
        return $files;
    }

    /**
     * A file that can change the services and is newer than the container.
     *
     * @param array<string> $classes classes of the services in the container
     */
    public function newerServiceFile(int $time, array $classes): ?string
    {
        $plugins = array_filter($this->plugins, fn($plugin) => $this->isActive($plugin, $classes));
        $directories = array_filter(array_map('realpath', [...$plugins, "$this->root/src", "$this->root/config"]));
        $files = $this->filesIn($directories, ['php', 'xml', 'yaml', 'yml'], ['node_modules', '.git', 'vendor']);
        foreach (["$this->root/composer.lock", ...$files] as $file) {
            if (!is_file($file) || filemtime($file) <= $time) {
                continue;
            }
            $path = $this->relative($file);
            if (self::isTest($path)) {
                continue;
            }
            if ($path === 'composer.lock' || self::isServiceFile($path) || (str_ends_with($file, '.php')
                && preg_match('/function\s+getSubscribedEvents\b|#\[\s*\\\\?(\w+\\\\)*As[A-Z]/', (string)file_get_contents($file)))
            ) {
                return $path;
            }
        }
        return null;
    }

    /**
     * Shopware makes a service of the main class of every active plugin.
     *
     * @param array<string> $classes classes of the services in the container
     */
    public function isActive(string $plugin, array $classes): bool
    {
        $namespaces = array_keys($this->json("$plugin/composer.json")['autoload']['psr-4'] ?? []);
        return (bool)array_filter($classes, static fn($class) => array_filter($namespaces, static fn($n) => str_starts_with($class, $n)));
    }

    public function testCommand(string $file): array
    {
        for ($directory = dirname($file); ; $directory = dirname($directory)) {
            foreach (['phpunit.xml', 'phpunit.xml.dist'] as $name) {
                $config = $directory === '.' ? $name : "$directory/$name";
                if (is_file("$this->root/$config")) {
                    return ['phpunit', 'vendor/bin/phpunit -c ' . escapeshellarg($config) . ' ' . escapeshellarg($file)];
                }
            }
            if ($directory === dirname($directory)) {
                return ['phpunit', null];
            }
        }
    }

    private static function isServiceFile(string $path): bool
    {
        return (bool)preg_match('~(^|/)(DependencyInjection|Resources/config)/.*\.(php|xml|ya?ml)$|^config/~', $path);
    }

    /** Only links that lead out of the project: a link to a plugin of this project is another name for the same files. */
    protected function links(): array
    {
        return $this->outside ??= array_filter(parent::links(), fn($real) => !str_starts_with($real, "$this->root/"), ARRAY_FILTER_USE_KEY);
    }

    /** @return list<string> */
    private function packagesForShopware(): array
    {
        $result = [];
        foreach ($this->packages as $directory => $package) {
            $names = [$package['name'], ...array_keys($package['require'] ?? [])];
            if (str_starts_with($package['type'] ?? '', 'shopware-') || preg_grep('~^shopware/~', $names)) {
                $result[] = $directory;
            }
        }
        return $result;
    }
}
