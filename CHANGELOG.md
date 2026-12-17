# Changelog

What each version of the PIM Agent bundle changed. The format is
[Keep a Changelog](https://keepachangelog.com/), versions follow
[Semantic Versioning](https://semver.org/), and each version is the tag `vX.Y.Z` in this
repository.

## [1.0.0]

### Added

- `pimAgentClassDefinition(class:)` on every Datahub GraphQL configuration: a class's data
  fields with their Pimcore type, localized and mandatory flags, static options, length and
  number limits, only for the classes and fields the key's own configuration exposes.
