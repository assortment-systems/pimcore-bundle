<?php

declare(strict_types=1);

namespace PimAgent\PimcoreBundle\GraphQL;

use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\GraphQL\Exception\ClientSafeException;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Helper\OptionsProviderResolver;

// Answers pimAgentClassDefinition. A key learns only what its own Datahub configuration already
// serves values of: the class must be one of the configuration's query entities, and the answer
// lists only the fields of that class's query schema. Reads the class definition; writes nothing.
// The errors are ClientSafeException, so their messages survive Datahub's prod mode.
final class ClassDefinitionReader
{
    // Read the stored definition as it is: outside the admin Pimcore does not enrich it anyway.
    private const STORED = ['suppressEnrichment' => true];

    /** @return array{name: string, fields: list<array<string, mixed>>} */
    public function read(string $className, mixed $configuration): array
    {
        if (!$configuration instanceof Configuration) {
            throw new ClientSafeException('permission denied: no Datahub configuration');
        }
        if (!in_array($className, $configuration->getQueryEntities(), true)) {
            throw new ClientSafeException(
                'permission denied: the class ' . $className
                    . ' is not in this Datahub configuration'
            );
        }
        $definition = ClassDefinition::getByName($className);
        if ($definition === null) {
            throw new ClientSafeException('class not found: ' . $className);
        }

        $topLevel = $definition->getFieldDefinitions(self::STORED);
        $localizedFields = $topLevel['localizedfields'] ?? null;
        $fields = [];
        foreach ($this->exposedNames($configuration, $className) as $name) {
            if (isset($topLevel[$name])) {
                $fields[] = $this->describe($topLevel[$name], false, $definition);
            } elseif ($localizedFields instanceof Data\Localizedfields) {
                $field = $localizedFields->getFieldDefinition($name, self::STORED);
                if ($field !== null) {
                    $fields[] = $this->describe($field, true, $definition);
                }
            }
        }

        return ['name' => (string) $definition->getName(), 'fields' => $fields];
    }

    /** @return list<string> the attributes of the query schema's plain columns, in its order */
    private function exposedNames(Configuration $configuration, string $className): array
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

    /** @return array<string, mixed> keyed as the PimAgentField GraphQL type */
    private function describe(Data $field, bool $localized, ClassDefinition $definition): array
    {
        [$options, $dynamicOptions] = $this->options($field, $definition);
        $title = $field->getTitle();
        $numeric = $field instanceof Data\Numeric ? $field : null;

        return [
            'name' => (string) $field->getName(),
            'title' => $title === '' ? null : $title,
            'fieldtype' => $field->getFieldType(),
            'localized' => $localized,
            'mandatory' => $field->getMandatory(),
            'options' => $options,
            'dynamicOptions' => $dynamicOptions,
            'maxLength' => $this->maxLength($field),
            'minValue' => $numeric?->getMinValue(),
            'maxValue' => $numeric?->getMaxValue(),
            'unsigned' => $numeric?->getUnsigned() ?? false,
        ];
    }

    /**
     * @return array{0: list<array{key: string, value: string}>|null, 1: bool}
     *         the options, and whether a provider computes them per object
     */
    private function options(Data $field, ClassDefinition $definition): array
    {
        if (!$field instanceof Data\Select && !$field instanceof Data\Multiselect) {
            return [null, false];
        }
        if ($field->useConfiguredOptions()) {
            // Language fields fill their options only inside the admin; fill them on a copy here.
            if ($field instanceof Data\Language || $field instanceof Data\Languagemultiselect) {
                $field = clone $field;
                $field->configureOptions();
            }

            return [$this->mapOptions($field->getOptions() ?? []), false];
        }

        $mode = $field instanceof Data\Select
            ? OptionsProviderResolver::MODE_SELECT
            : OptionsProviderResolver::MODE_MULTISELECT;
        $provider = OptionsProviderResolver::resolveProvider(
            $field->getOptionsProviderClass(),
            $mode
        );
        $context = ['class' => $definition, 'fieldname' => $field->getName()];
        try {
            if ($provider !== null && $provider->hasStaticOptions($context, $field)) {
                return [$this->mapOptions($provider->getOptions($context, $field)), false];
            }
        } catch (\Throwable) {
            // A provider that cannot answer without an object computes its options per object.
        }

        return [null, true];
    }

    /**
     * @param array<array{key: mixed, value: mixed}> $options
     *
     * @return list<array{key: string, value: string}>
     */
    private function mapOptions(array $options): array
    {
        return array_map(
            static fn (array $option): array => [
                'key' => (string) $option['key'],
                'value' => (string) $option['value'],
            ],
            array_values($options)
        );
    }

    private function maxLength(Data $field): ?int
    {
        $length = match (true) {
            $field instanceof Data\Input => $field->getColumnLength(),
            $field instanceof Data\Textarea => $field->getMaxLength(),
            default => null,
        };

        return $length !== null && $length > 0 ? $length : null;
    }
}
