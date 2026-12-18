<?php

declare(strict_types=1);

namespace PimAgent\PimcoreBundle\GraphQL;

use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\GraphQL\Exception\ClientSafeException;

// What the Datahub configuration a request's API key belongs to serves. Every root field the
// bundle adds answers only within it (ADR 0010, D3). The errors are ClientSafeException, so
// their messages survive Datahub's prod mode.
final class KeyConfiguration
{
    /** The configuration Datahub put in the GraphQL context after it accepted the key. */
    public static function of(mixed $configuration): Configuration
    {
        if (!$configuration instanceof Configuration) {
            throw new ClientSafeException('permission denied: no Datahub configuration');
        }

        return $configuration;
    }

    /** @return list<string> the attributes of the query schema's plain columns, in its order */
    public static function exposedNames(Configuration $configuration, string $className): array
    {
        $names = [];
        foreach ($configuration->getQueryColumnConfig($className)['columns'] ?? [] as $column) {
            $attribute = $column['attributes']['attribute'] ?? null;
            if (($column['isOperator'] ?? false) === false && is_string($attribute)) {
                $names[] = $attribute;
            }
        }

        return $names;
    }

    public static function requireExposed(
        Configuration $configuration,
        string $className,
        string $field,
    ): void
    {
        if (!in_array($field, self::exposedNames($configuration, $className), true)) {
            throw new ClientSafeException(
                'permission denied: the field ' . $field . ' is not in this Datahub configuration'
            );
        }
    }
}
