# Changelog

What each version of the PIM Agent bundle changed. The format is
[Keep a Changelog](https://keepachangelog.com/), versions follow
[Semantic Versioning](https://semver.org/), and each version is the tag `vX.Y.Z` in this
repository.

## [1.1.0]

### Added

- Export profiles: a customer registers their own export under `pim_agent.export_profiles`
  (a console command) or as an `ExportProfile` service, and names the Datahub configurations
  that may use it.
- `pimAgentExportProfiles`, `pimAgentExportReadiness(profile:, ids:, skuField:)` and
  `pimAgentExportRun(profile:, run:, skuField:)` on every Datahub GraphQL configuration, and the
  mutation `pimAgentStartExport(profile:, ids:)`, which hands a run to the Messenger worker
  (`pim_agent.export_transport`, `pimcore_core` by default). A run is never sent twice.

## [1.0.0]

### Added

- `pimAgentClassDefinition(class:)` on every Datahub GraphQL configuration: a class's data
  fields with their Pimcore type, localized and mandatory flags, static options, length and
  number limits, only for the classes and fields the key's own configuration exposes.
