# PIM Agent bundle for Pimcore

A Symfony bundle installed inside a customer's Pimcore. It lets PIM Agent read a product
class's field types, select options, mandatory flags and length and number limits, and check
products against and start the customer's own exports, which Pimcore's Datahub GraphQL does
not serve on its own: Datahub has no query that describes a class's fields, and no way to say
whether a product is ready for an export or to start one.

## What it adds

Four read-only root fields on the `Query` type and one on the `Mutation` type of every Datahub
GraphQL configuration:

```graphql
pimAgentClassDefinition(class: String!): PimAgentClassDefinition!
pimAgentExportProfiles: [PimAgentExportProfile!]!
pimAgentExportReadiness(profile: String!, ids: [Int!]!, skuField: String!): PimAgentExportReadiness!
pimAgentExportRun(profile: String!, run: String!, skuField: String!): PimAgentExportRun!

# Mutation
pimAgentStartExport(profile: String!, ids: [Int!]!): PimAgentExportStart!
```

They go through Datahub's documented extension points for custom queries and mutations, so
they are served by the same endpoint and API key the agent already uses, and each follows the
Datahub configuration that key belongs to.

- **Class definitions.** A key can ask only for a class that its configuration's query schema
  contains, and the answer lists only the fields that schema exposes. Anything else answers
  `permission denied`.
- **Export profiles** (see [below](#export-profiles)). A key sees a profile only when the
  profile names the key's Datahub configuration and that configuration serves the profile's
  class; any other profile answers `export profile not found`, whether it exists or not. The
  `skuField` must be a field the configuration exposes for the class.
- **Readiness** is computed inside Pimcore, for each requested object the key may read
  (Datahub's own workspace check; any other id is left out, never reported): not published is
  `product_inactive`; an empty required field is `required_value_missing`, per language for a
  localized field, or `no_image` for an image or gallery field; then the profile's own
  checks. Every one of these blocks the export. Problems with the profile itself, such as a
  command that is not registered, are answered once as `channelIssues`.
- **Starting an export** records a run of the requested objects the key may read and sends it
  to a Messenger worker. A run of no objects is completed at once and runs nothing. The run is
  kept for seven days in Pimcore's `tmp_store` and can be read back only through the same
  profile and Datahub configuration: `running`, then `completed`, `completed_with_errors` or
  `failed` with the reason, and a result per object.

It changes no object. The only thing it starts is an export the customer configured.

## Versions

Checked live against Pimcore 11.5 with data-hub 1.9. Pimcore 2026.x with data-hub 2026.x is
covered by reading the source only.

What each version changed: [CHANGELOG.md](CHANGELOG.md).

## Installation

1. Require the package in the Pimcore project:

   ```bash
   composer require assortment-systems/pimcore-bundle:^1.1
   ```

2. Register the bundle in `config/bundles.php`:

   ```php
   PimAgent\PimcoreBundle\PimAgentBundle::class => ['all' => true],
   ```

3. Clear the cache: `bin/console cache:clear`.
4. In PIM Agent, open the Pimcore connection, choose Change setup and save it again (or connect
   for the first time). The save finds the bundle and the export profiles the key may see, and
   from then on the agent reads class definitions and, when it found a profile for the
   connection's product class, checks readiness and starts exports.

No Datahub configuration needs to change.

### Updating

Run `composer update assortment-systems/pimcore-bundle`, then `bin/console cache:clear`. The
version's entry in [CHANGELOG.md](CHANGELOG.md) says if anything else is needed.

## Export profiles

An export profile is one of your own exports, which PIM Agent shows as a channel. Most Pimcore
exports are console commands run by cron; register one in `config/packages/pim_agent.yaml`:

```yaml
pim_agent:
  # The Messenger transport export runs are sent to. Default: pimcore_core.
  export_transport: pimcore_core
  export_profiles:
    # The id, [a-z0-9_-]{1,64}, unique among all profiles.
    shop-feed:
      name: Shop feed # required: the name a person reads
      type: pimcore_export # default: pimcore_export
      type_label: Pimcore export # default: Pimcore export
      class: Product # required: the data-object class it exports
      datahub_configurations: [agent] # required, at least one: whose keys may see and start it
      required_fields: [name, price] # default []: fields that must hold a value
      languages: [en, de] # default []: every valid language
      command: app:shop-feed # required: the console command that runs the export
      ids_option: ids # default: ids
```

- **Who may use it.** Only API keys of the Datahub configurations listed under
  `datahub_configurations`, and only when that configuration also serves the profile's `class`.
  Datahub keys carry no roles, so listing a configuration here is the grant.
- **How the command runs.** In-process in the Messenger worker, never through a shell, with the
  object ids in one option: `bin/console app:shop-feed --ids=1,2,3`. Exit code 0 marks every
  object synced; any other marks the run failed, with the end of the command's output as the
  reason. A failed command may have sent some products already, so the agent records their
  outcome as unknown and never sends them again on its own; check the channel before starting
  the export again. The command receives only ids the key may read, and is never run with none.
- **The worker.** The runs go to the `export_transport`, `pimcore_core` by default, which a
  Pimcore 11 installation already consumes (`bin/console messenger:consume pimcore_core`). If
  you name another transport, run a worker for it. A worker claims a run before it exports
  anything, and a run is never sent twice. If Messenger delivers the same run again (the worker
  died, or the export outlived the transport's redelivery timeout), the run is not started
  again; once it has also shown no progress for ten minutes it reads as `failed`, with a note
  that it was interrupted and not run again. Start it again to send the rest. A command profile
  shows progress only when its command ends, so a command that runs longer than the redelivery
  timeout can read as interrupted while it still runs; its own end then sets the run's real
  result. Raise the transport's `redeliver_timeout` above your longest export to avoid that.

For per-object results or checks of your own, implement
`PimAgent\PimcoreBundle\Export\ExportProfile` in a service instead. Autoconfiguration tags it
`pim_agent.export_profile`, and the agent sees it as it sees a configured profile. Each method
of the interface says what it is for; in short:

- `channelIssues()` answers what keeps the whole profile from running;
- `issues($object)` adds your own checks on one object, after the built-in ones, as
  `ExportIssue`s (a code of your own is shown by its label);
- `export($objects, $progress)` runs in the worker and reports each object through
  `$progress->synced()`, `skipped()` or `failed()`. A throw marks the run failed.

## Licence

MIT; see [LICENSE](LICENSE).
