<?php

declare(strict_types=1);

namespace PimAgent\PimcoreBundle\Export;

use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\GraphQL\Exception\ClientSafeException;

// Every export profile of this Pimcore: the configured ones and the services tagged
// pim_agent.export_profile. A key sees a profile only when the profile names the key's Datahub
// configuration and that configuration serves the profile's class (ADR 0011, D3).
final class ExportProfiles
{
    public const ID_PATTERN = '/^[a-z0-9_-]{1,64}$/';

    /** @return string the error for an id that does not match ID_PATTERN */
    public static function invalidIdMessage(string $id): string
    {
        return 'The export profile id "' . $id . '" is not [a-z0-9_-]{1,64}.';
    }

    /** @var array<string, ExportProfile>|null by id, ordered by id; built on first use */
    private ?array $byId = null;

    /** @param iterable<ExportProfile> $profiles */
    public function __construct(private readonly iterable $profiles)
    {
    }

    /** @return list<ExportProfile> the profiles a key of this configuration may see, ordered by id */
    public function visibleTo(Configuration $configuration): array
    {
        return array_values(array_filter(
            $this->all(),
            static fn (ExportProfile $profile): bool => self::isVisible($profile, $configuration)
        ));
    }

    /** The profile, when a key of this configuration may see it; the same error otherwise. */
    public function find(string $id, Configuration $configuration): ExportProfile
    {
        $profile = $this->byId($id);
        if ($profile === null || !self::isVisible($profile, $configuration)) {
            throw new ClientSafeException('export profile not found: ' . $id);
        }

        return $profile;
    }

    /** The profile with no access check: for the worker, which acts on a run already started. */
    public function byId(string $id): ?ExportProfile
    {
        return $this->all()[$id] ?? null;
    }

    private static function isVisible(ExportProfile $profile, Configuration $configuration): bool
    {
        return in_array($configuration->getName(), $profile->datahubConfigurations(), true)
            && in_array($profile->className(), $configuration->getQueryEntities(), true);
    }

    /** @return array<string, ExportProfile> */
    private function all(): array
    {
        if ($this->byId !== null) {
            return $this->byId;
        }

        $byId = [];
        foreach ($this->profiles as $profile) {
            $id = $profile->id();
            if (preg_match(self::ID_PATTERN, $id) !== 1) {
                throw new \LogicException(self::invalidIdMessage($id));
            }
            if (isset($byId[$id])) {
                throw new \LogicException(
                    'Two PIM Agent export profiles have the id "' . $id . '".'
                );
            }
            $byId[$id] = $profile;
        }
        ksort($byId, SORT_STRING);

        return $this->byId = $byId;
    }
}
