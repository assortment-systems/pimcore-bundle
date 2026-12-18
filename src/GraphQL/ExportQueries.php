<?php

declare(strict_types=1);

namespace PimAgent\PimcoreBundle\GraphQL;

use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use PimAgent\PimcoreBundle\Export\ExportProfile;
use PimAgent\PimcoreBundle\Export\ExportProfiles;
use PimAgent\PimcoreBundle\Export\ExportRuns;
use PimAgent\PimcoreBundle\Export\ReadinessChecker;
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\Model\QueryTypeEvent;
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\QueryEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

// Adds the export-profile reads to the Query type of every Datahub GraphQL configuration:
// pimAgentExportProfiles, pimAgentExportReadiness and pimAgentExportRun. Each answers only within
// the key's own configuration (ExportProfiles decides which profiles it sees). Reads only.
final class ExportQueries implements EventSubscriberInterface
{
    public function __construct(
        private readonly ExportProfiles $profiles,
        private readonly ReadinessChecker $readiness,
        private readonly ExportRuns $runs,
    )
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [QueryEvents::PRE_BUILD => 'addQueries'];
    }

    public function addQueries(QueryTypeEvent $event): void
    {
        // Built per schema build: a graphql-php type belongs to the one schema it is part of.
        $issue = new ObjectType([
            'name' => 'PimAgentExportIssue',
            'fields' => [
                'code' => Type::nonNull(Type::string()),
                'blocking' => Type::nonNull(Type::boolean()),
                'field' => Type::string(),
                'label' => Type::string(),
            ],
        ]);
        $profile = new ObjectType([
            'name' => 'PimAgentExportProfile',
            'fields' => [
                'id' => Type::nonNull(Type::string()),
                'name' => Type::nonNull(Type::string()),
                'type' => Type::nonNull(Type::string()),
                'typeLabel' => Type::nonNull(Type::string()),
                'status' => Type::nonNull(Type::string()),
                'class' => Type::nonNull(Type::string()),
            ],
        ]);
        $productReadiness = new ObjectType([
            'name' => 'PimAgentProductReadiness',
            'fields' => [
                'id' => Type::nonNull(Type::int()),
                'sku' => Type::string(),
                'issues' => Type::nonNull(Type::listOf(Type::nonNull($issue))),
            ],
        ]);
        $readiness = new ObjectType([
            'name' => 'PimAgentExportReadiness',
            'fields' => [
                'channelIssues' => Type::nonNull(Type::listOf(Type::nonNull($issue))),
                'products' => Type::nonNull(Type::listOf(Type::nonNull($productReadiness))),
            ],
        ]);
        $result = new ObjectType([
            'name' => 'PimAgentExportResult',
            'fields' => [
                'id' => Type::nonNull(Type::int()),
                'sku' => Type::string(),
                'outcome' => Type::nonNull(Type::string()),
                'code' => Type::string(),
                'message' => Type::string(),
            ],
        ]);
        $run = new ObjectType([
            'name' => 'PimAgentExportRun',
            'fields' => [
                'run' => Type::nonNull(Type::string()),
                'profile' => Type::nonNull(Type::string()),
                'status' => Type::nonNull(Type::string()),
                'total' => Type::nonNull(Type::int()),
                'processed' => Type::nonNull(Type::int()),
                'lastError' => Type::string(),
                'results' => Type::nonNull(Type::listOf(Type::nonNull($result))),
            ],
        ]);
        $ids = Type::nonNull(Type::listOf(Type::nonNull(Type::int())));
        $string = Type::nonNull(Type::string());

        $config = $event->getConfig();
        $config['fields']['pimAgentExportProfiles'] = [
            'type' => Type::nonNull(Type::listOf(Type::nonNull($profile))),
            'resolve' => fn (mixed $source, array $args, mixed $context): array => array_map(
                static fn (ExportProfile $visible): array => [
                    'id' => $visible->id(),
                    'name' => $visible->name(),
                    'type' => $visible->type(),
                    'typeLabel' => $visible->typeLabel(),
                    'status' => 'active',
                    'class' => $visible->className(),
                ],
                $this->profiles->visibleTo(KeyConfiguration::of($context['configuration'] ?? null))
            ),
        ];
        $config['fields']['pimAgentExportReadiness'] = [
            'type' => Type::nonNull($readiness),
            'args' => [
                'profile' => ['type' => $string],
                'ids' => ['type' => $ids],
                'skuField' => ['type' => $string],
            ],
            'resolve' => fn (mixed $source, array $args, mixed $context): array => $this->answerReadiness($args, $context),
        ];
        $config['fields']['pimAgentExportRun'] = [
            'type' => Type::nonNull($run),
            'args' => [
                'profile' => ['type' => $string],
                'run' => ['type' => $string],
                'skuField' => ['type' => $string],
            ],
            'resolve' => fn (mixed $source, array $args, mixed $context): array => $this->answerRun($args, $context),
        ];
        $event->setConfig($config);
    }

    /**
     * @param array{profile: string, ids: list<int>, skuField: string} $args
     *
     * @return array<string, mixed>
     */
    private function answerReadiness(array $args, mixed $context): array
    {
        $configuration = KeyConfiguration::of($context['configuration'] ?? null);
        $profile = $this->profiles->find($args['profile'], $configuration);

        return $this->readiness->check($profile, $args['ids'], $args['skuField'], $configuration);
    }

    /**
     * @param array{profile: string, run: string, skuField: string} $args
     *
     * @return array<string, mixed>
     */
    private function answerRun(array $args, mixed $context): array
    {
        $configuration = KeyConfiguration::of($context['configuration'] ?? null);
        $profile = $this->profiles->find($args['profile'], $configuration);
        KeyConfiguration::requireExposed($configuration, $profile->className(), $args['skuField']);
        $run = $this->runs->read($profile->id(), $args['run'], (string) $configuration->getName());

        // The SKU is read live, and only of an object the key may still read.
        $objects = [];
        $resultIds = array_map(static fn (array $result): int => $result['id'], $run['results']);
        foreach ($this->readiness->visibleObjects($profile, $resultIds) as $object) {
            $objects[(int) $object->getId()] = $object;
        }
        $run['results'] = array_map(
            fn (array $result): array => $result + [
                'sku' => isset($objects[$result['id']])
                    ? $this->readiness->sku($objects[$result['id']], $args['skuField'])
                    : null,
            ],
            $run['results']
        );

        return $run;
    }
}
