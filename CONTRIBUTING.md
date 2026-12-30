# Contributing

- `main` has the releases.
- `develop` has the finished work for the next release.
- A release is prepared in a branch with its number, for example `0.1.0`.

## A change

Make a branch from `develop`, write a test that fails without your change, run `composer test` and open a pull request against `develop`. GitHub suggests `main`, so change the base.

## A change that also needs the engine

The common part is in [impact-graph-engine](https://github.com/SilinMykola/impact-graph-engine). To work on both, clone it next to this repository and connect it:

```bash
composer config repositories.engine '{"type": "path", "url": "../impact-graph-engine", "options": {"versions": {"silin/impact-graph-engine": "0.1.99"}}}'
composer update
```

Do not commit this change of `composer.json`. `composer config --unset repositories.engine` and `composer update` take it back.

The engine is released first. Then raise its version in the `composer.json` of this tool, if the tool needs the new one. Never require a branch of the engine: Composer then refuses the tool in a shop that accepts only stable packages.

## A release

1. Make the branch `0.1.0` from `develop`. In the README, remove the notes about features that are not released yet.
2. Test it: `composer test`; `diff` and `symbol` on a real shop, compared with the release before; the pages in a browser, they have no automated tests; the README examples. Fix what you find in this branch.
3. Merge it into `main`, tag `v0.1.0` there and publish the GitHub release.
4. Merge `main` into `develop` and go on there.

Use merge commits. A squashed release makes `main` and `develop` drift apart.
