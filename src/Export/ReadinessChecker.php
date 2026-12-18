<?php

declare(strict_types=1);

namespace PimAgent\PimcoreBundle\Export;

use PimAgent\PimcoreBundle\GraphQL\KeyConfiguration;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\GraphQL\Exception\ClientSafeException;
use Pimcore\Bundle\DataHubBundle\WorkspaceHelper;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Service;
use Pimcore\Tool;

// Answers pimAgentExportReadiness: whether each object would pass a profile's export, computed
// inside Pimcore so the agent copies none of the export's rules. Built-in checks first
// (published, then each required field in each language), then the profile's own. Objects the
// key may not read are left out, never reported. Reads only.
final class ReadinessChecker
{
    private const IMAGE_FIELDS = [
        Data\Image::class,
        Data\Hotspotimage::class,
        Data\ImageGallery::class,
        Data\ExternalImage::class,
    ];

    /**
     * @param list<int> $ids
     *
     * @return array{channelIssues: list<array<string, mixed>>, products: list<array<string, mixed>>}
     *         keyed as PimAgentExportReadiness
     */
    public function check(
        ExportProfile $profile,
        array $ids,
        string $skuField,
        Configuration $configuration,
    ): array
    {
        KeyConfiguration::requireExposed($configuration, $profile->className(), $skuField);

        $channelIssues = $profile->channelIssues();
        $required = [];
        $definition = ClassDefinition::getByName($profile->className());
        foreach ($profile->requiredFields() as $name) {
            $field = $definition === null ? null : $this->fieldDefinition($definition, $name);
            if ($field === null) {
                $channelIssues[] = new ExportIssue(
                    'other',
                    true,
                    null,
                    'The export profile requires the field ' . $name . ', which the class '
                        . $profile->className() . ' does not have.'
                );
            } else {
                $required[] = $field;
            }
        }
        $languages = $profile->languages() ?: Tool::getValidLanguages();

        $products = [];
        foreach ($this->visibleObjects($profile, $ids) as $object) {
            $products[] = [
                'id' => (int) $object->getId(),
                'sku' => $this->sku($object, $skuField),
                'issues' => self::toArrays($this->issues($profile, $object, $required, $languages)),
            ];
        }

        return ['channelIssues' => self::toArrays($channelIssues), 'products' => $products];
    }

    /**
     * The objects a key of the current Datahub configuration may read, among $ids: an id that
     * does not exist, is not of the profile's class or is outside the key's workspaces is left
     * out. In request order, each id once.
     *
     * @param list<int> $ids
     *
     * @return list<Concrete>
     */
    public function visibleObjects(ExportProfile $profile, array $ids): array
    {
        $objects = [];
        foreach (array_unique($ids) as $id) {
            $object = Concrete::getById($id);
            if ($object instanceof Concrete
                && $object->getClassName() === $profile->className()
                && $this->readable($object)
            ) {
                $objects[] = $object;
            }
        }

        return $objects;
    }

    /** The object's value of $skuField as text, inherited where the class inherits; null when empty. */
    public function sku(Concrete $object, string $skuField): ?string
    {
        if (!method_exists($object, 'get' . ucfirst($skuField))) {
            return null;
        }
        $value = Service::useInheritedValues(true, static fn (): mixed => $object->get($skuField));

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    /**
     * @param list<array{0: Data, 1: bool}> $required each field, and whether it is localized
     * @param list<string> $languages
     *
     * @return list<ExportIssue>
     */
    private function issues(ExportProfile $profile, Concrete $object, array $required, array $languages): array
    {
        $issues = [];
        if (!$object->isPublished()) {
            $issues[] = new ExportIssue('product_inactive', true, null, 'The product is not published.');
        }

        foreach ($required as [$field, $localized]) {
            $name = (string) $field->getName();
            foreach ($localized ? $languages : [null] as $language) {
                $value = Service::useInheritedValues(
                    true,
                    static fn (): mixed => $object->get($name, $language)
                );
                if (!$field->isEmpty($value)) {
                    continue;
                }
                $title = $field->getTitle() !== '' ? $field->getTitle() : $name;
                $issues[] = new ExportIssue(
                    $this->isImage($field) ? 'no_image' : 'required_value_missing',
                    true,
                    $name,
                    $language === null ? $title : $title . ' (' . $language . ')'
                );
            }
        }

        array_push($issues, ...$profile->issues($object));

        return $issues;
    }

    /** @return array{0: Data, 1: bool}|null the field, and whether it is localized */
    private function fieldDefinition(ClassDefinition $definition, string $name): ?array
    {
        $field = $definition->getFieldDefinition($name);
        if ($field instanceof Data) {
            return [$field, false];
        }
        $localizedFields = $definition->getFieldDefinition('localizedfields');
        $field = $localizedFields instanceof Data\Localizedfields
            ? $localizedFields->getFieldDefinition($name)
            : null;

        return $field instanceof Data ? [$field, true] : null;
    }

    private function isImage(Data $field): bool
    {
        foreach (self::IMAGE_FIELDS as $class) {
            if ($field instanceof $class) {
                return true;
            }
        }

        return false;
    }

    // Datahub's own workspace check; a refusal is a hidden object, whichever way it is answered.
    private function readable(Concrete $object): bool
    {
        try {
            return WorkspaceHelper::checkPermission($object, 'read') === true;
        } catch (ClientSafeException) {
            return false;
        }
    }

    /**
     * @param list<ExportIssue> $issues
     *
     * @return list<array<string, mixed>>
     */
    private static function toArrays(array $issues): array
    {
        return array_map(static fn (ExportIssue $issue): array => $issue->toArray(), $issues);
    }
}
