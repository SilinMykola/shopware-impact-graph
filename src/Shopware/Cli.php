<?php
declare(strict_types=1);

namespace ImpactGraph\Shopware;

final class Cli extends \ImpactGraph\Cli
{
    protected const PROJECT = Project::class;
    protected const USAGE = <<<'TXT'
        Shows what a change affects in a Shopware 6 project.

          shopware-impact-graph diff [base]  changes since the branch left "base" (default HEAD: uncommitted changes)
          shopware-impact-graph symbol Class[::method]

          --path=DIR      a path inside the project (default: current directory)
          --depth=N       levels of callers to follow (default 2)
          --format=text|json|html|markdown
                          markdown: only what to check, for a comment
          --output=FILE   write to a file instead of the terminal
          --editor=phpstorm|none
                          links in the HTML page that open PhpStorm (default phpstorm)
          --editor-path=DIR
                          the project folder on your machine, if you run this in a container
          --no-index      do not read or write the index in var/impact-graph

        TXT;
}
