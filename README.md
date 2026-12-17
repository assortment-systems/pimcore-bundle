# PIM Agent bundle for Pimcore

A Symfony bundle installed inside a customer's Pimcore. It lets PIM Agent read a product
class's field types, select options, mandatory flags and length and number limits, which
Pimcore's Datahub GraphQL does not serve on its own: Datahub has no query that describes a
class's fields.

## What it adds

One read-only root field on the `Query` type of every Datahub GraphQL configuration:

```graphql
pimAgentClassDefinition(class: String!): PimAgentClassDefinition!
```

It goes through Datahub's documented extension point for custom queries, so it is served by
the same endpoint and API key the agent already uses. It follows each Datahub configuration's
query schema: a key can ask only for a class that configuration's query schema contains, and
the answer lists only the fields that schema exposes. Anything else answers
`permission denied`. It writes nothing.

## Versions

Checked live against Pimcore 11.5 with data-hub 1.9. Pimcore 2026.x with data-hub 2026.x is
covered by reading the source only.

What each version changed: [CHANGELOG.md](CHANGELOG.md).

## Installation

1. Require the package in the Pimcore project:

   ```bash
   composer require assortment-systems/pimcore-bundle:^1.0
   ```

2. Register the bundle in `config/bundles.php`:

   ```php
   PimAgent\PimcoreBundle\PimAgentBundle::class => ['all' => true],
   ```

3. Clear the cache: `bin/console cache:clear`.
4. In PIM Agent, open the Pimcore connection, choose Change setup and save it again (or connect
   for the first time). The save finds the bundle, and from then on the agent reads class
   definitions.

No Datahub configuration needs to change.

### Updating

Run `composer update assortment-systems/pimcore-bundle`, then `bin/console cache:clear`. The
version's entry in [CHANGELOG.md](CHANGELOG.md) says if anything else is needed.

## Licence

MIT; see [LICENSE](LICENSE).
