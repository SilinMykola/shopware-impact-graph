# shopware-impact-graph

**See what a Shopware 6 change really touches, before you merge it.** Shopware connects code through decorators, event listeners, message handlers and routes, so "find usages" shows only a part of the picture. This tool reads PHP and the service container together and draws the rest.

[![CI](https://github.com/SilinMykola/shopware-impact-graph/actions/workflows/ci.yml/badge.svg)](https://github.com/SilinMykola/shopware-impact-graph/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/silin/shopware-impact-graph.svg)](https://packagist.org/packages/silin/shopware-impact-graph)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP 8.2+](https://img.shields.io/badge/php-8.2%2B-777bb4.svg)](composer.json)

You get an interactive HTML page in one file, a text report for the terminal, Markdown or JSON. No code of the shop is executed, and no database or running shop is needed.

For Magento 2 and Mage-OS there is [magento-impact-graph](https://github.com/SilinMykola/magento-impact-graph).

## Quick start

```bash
composer require --dev silin/shopware-impact-graph
vendor/bin/impact-graph diff origin/main --format=html --output=change.html
```

Open `change.html` in a browser. The examples below write `impact-graph` for `vendor/bin/impact-graph`.

Or keep it outside the shop, without changing its `composer.json`:

```bash
git clone https://github.com/SilinMykola/shopware-impact-graph.git
cd shopware-impact-graph && composer install --no-dev
bin/impact-graph diff origin/main --path=/path/to/shopware
```

## What it shows

```bash
impact-graph diff origin/main                # what your branch affects
impact-graph symbol 'Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingRoute::load'   # before you change anything
```

- **What to check:** routes, message handlers, scheduled tasks and console commands that lead to the change, and the tests that reach it, with the commands that run them. The command of a test uses the nearest `phpunit.xml` or `phpunit.xml.dist`. Changed methods that no test was found to reach are listed too.
- **Callers** of a changed method in the core, in packages and in plugins, also in plugins that are not active.
- **Decorators** of a changed service in the order in which they run, and for a changed decorator the service that it wraps.
- **Events** that the code dispatches, with their listeners and priorities, and for a changed listener the places that dispatch its event.

`diff` compares the working tree with the commit where your branch left the base. Without a base it shows uncommitted changes. New files must be known to git (`git add`).

### A plugin with its own git

If a plugin has its own git repository, start `diff` in its folder, or name the folder with `--path`:

```bash
cd custom/plugins/AcmePlugin && /path/to/shopware/vendor/bin/impact-graph diff origin/main
```

The base is a branch of the plugin, and the report shows what the change affects in the whole shop. This also works for a plugin that is a link to a folder outside the shop. In the root of the shop, `diff` compares the shop and names the plugins that have their own git.

## The service container

Decorators, listeners, message handlers and commands come from the service container that Symfony writes to `var/cache` in debug mode. If it is not there, the report says so and shows the rest. Run this command in the folder of the shop to create it:

```bash
APP_ENV=dev APP_DEBUG=1 bin/console cache:clear
```

The report also says when the container can be older than your code, and when the plugin that you changed is not active.

## Versions

The rules cover Shopware 6.4.8 to 6.7. They were checked on real installations of 6.4.20.2, 6.5.8.19, 6.6.10.34, 6.7.0.0 and 6.7.17.1. In all of them the event listeners and their order are the same as in the answer of `bin/console debug:event-dispatcher`.

**Not supported yet:** a map of the project or of one plugin, pull requests by their number, E2E coverage and an MCP server, which the tool for Magento has. Twig, JavaScript, apps and the repository `shopware/shopware` itself are not followed. A changed service configuration is listed, but not followed. A route is not shown if the tool cannot read its path, for example the value of an enum.

## The HTML page

Two views: **Steps**, from the cause to its effects, and **Network**, a live map. Select an item to see its details and double-click it to open the file in PhpStorm. In the network, drag a dot and its neighbours follow, point at it to see its neighbours, select a group to hide it. The page makes no network requests.

## Options

| Option | Meaning |
|---|---|
| `--path=DIR` | a path inside the Shopware project, default: current directory. `diff` compares the git repository that is the nearest to it |
| `--depth=N` | levels of callers to follow for a change, default 2 |
| `--format=text\|json\|html\|markdown` | default: text. `markdown` has only what to check |
| `--output=FILE` | write to a file |
| `--editor=phpstorm\|none` | links that open PhpStorm at the right line. They contain the path of the project on your machine: use `none` for a page that you share |
| `--editor-path=DIR` | the project folder on your machine, if you run the tool in a container |
| `--no-index` | do not read or write the index |

The index is one file in `var/impact-graph` of the shop, with what the tool has read from PHP files. Every file is compared by its content, so the index is never out of date. It has its own `.gitignore`. To remove it, delete the folder.

## How far to trust it

- **Certain** links are proven by declared types, inheritance and the service container.
- **Possible** links: the caller knows only a parent class or interface, and the container does not tell which class it gets.
- **Not certain** calls have a matching method name on a receiver of unknown type. They are listed, never dropped silently.

An object that is called as a function, `$tool()`, leads to its `__invoke`. If its type is not known, the call is not listed, because it is nearly always a closure.

Not followed: variable method names, event names built at runtime, and trait methods that are renamed with `as` or chosen with `insteadof`. A change of a `use` line alone is listed, but not followed. An empty result means "nothing found", not "safe".

## Develop

```bash
composer install
composer test
```

Changes go to the branch `develop`. [CONTRIBUTING.md](https://github.com/SilinMykola/shopware-impact-graph/blob/develop/CONTRIBUTING.md) explains the branches, how a release is made, and how to work on the [engine](https://github.com/SilinMykola/impact-graph-engine) at the same time.

## Credits

Created by [Mykola Silin](https://github.com/SilinMykola) together with [Claude](https://claude.com) by Anthropic: the idea, requirements and direction are mine, and most of the code was written by Claude.
