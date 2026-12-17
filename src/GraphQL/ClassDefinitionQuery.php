<?php

declare(strict_types=1);

namespace PimAgent\PimcoreBundle\GraphQL;

use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\Model\QueryTypeEvent;
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\QueryEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

// Adds pimAgentClassDefinition(class: String!) to the Query type of every Datahub GraphQL
// configuration, through Datahub's documented extension point for custom queries. Datahub has
// already refused a bad API key before any resolver runs; what the key may see is decided by
// ClassDefinitionReader from the key's own configuration.
final class ClassDefinitionQuery implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [QueryEvents::PRE_BUILD => 'addQuery'];
    }

    public function addQuery(QueryTypeEvent $event): void
    {
        // Built per schema build: a graphql-php type belongs to the one schema it is part of.
        $option = new ObjectType([
            'name' => 'PimAgentOption',
            'fields' => [
                'key' => Type::nonNull(Type::string()),
                'value' => Type::nonNull(Type::string()),
            ],
        ]);
        $field = new ObjectType([
            'name' => 'PimAgentField',
            'fields' => [
                'name' => Type::nonNull(Type::string()),
                'title' => Type::string(),
                'fieldtype' => Type::nonNull(Type::string()),
                'localized' => Type::nonNull(Type::boolean()),
                'mandatory' => Type::nonNull(Type::boolean()),
                'options' => Type::listOf(Type::nonNull($option)),
                'dynamicOptions' => Type::nonNull(Type::boolean()),
                'maxLength' => Type::int(),
                'minValue' => Type::float(),
                'maxValue' => Type::float(),
                'unsigned' => Type::nonNull(Type::boolean()),
            ],
        ]);
        $definition = new ObjectType([
            'name' => 'PimAgentClassDefinition',
            'fields' => [
                'name' => Type::nonNull(Type::string()),
                'fields' => Type::nonNull(Type::listOf(Type::nonNull($field))),
            ],
        ]);

        $config = $event->getConfig();
        $config['fields']['pimAgentClassDefinition'] = [
            'type' => Type::nonNull($definition),
            'args' => ['class' => ['type' => Type::nonNull(Type::string())]],
            'resolve' => static fn (mixed $source, array $args, mixed $context): array =>
                (new ClassDefinitionReader())->read($args['class'], $context['configuration'] ?? null),
        ];
        $event->setConfig($config);
    }
}
