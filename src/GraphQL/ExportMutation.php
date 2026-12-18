<?php

declare(strict_types=1);

namespace PimAgent\PimcoreBundle\GraphQL;

use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use PimAgent\PimcoreBundle\Export\ExportProfiles;
use PimAgent\PimcoreBundle\Export\ExportRuns;
use PimAgent\PimcoreBundle\Export\ReadinessChecker;
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\Model\MutationTypeEvent;
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\MutationEvents;
use Pimcore\Model\DataObject\Concrete;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

// Adds pimAgentStartExport(profile, ids) to the Mutation type of every Datahub GraphQL
// configuration, through Datahub's documented extension point for custom mutations. It starts
// the customer's own export of the objects the key may read, and changes no object itself; the
// run is read back with pimAgentExportRun.
final class ExportMutation implements EventSubscriberInterface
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
        return [MutationEvents::PRE_BUILD => 'addMutation'];
    }

    public function addMutation(MutationTypeEvent $event): void
    {
        // Built per schema build, and only here: the query schema of the same build has its own types.
        $start = new ObjectType([
            'name' => 'PimAgentExportStart',
            'fields' => [
                'run' => Type::nonNull(Type::string()),
                'total' => Type::nonNull(Type::int()),
            ],
        ]);

        $config = $event->getConfig();
        $config['fields']['pimAgentStartExport'] = [
            'type' => Type::nonNull($start),
            'args' => [
                'profile' => ['type' => Type::nonNull(Type::string())],
                'ids' => ['type' => Type::nonNull(Type::listOf(Type::nonNull(Type::int())))],
            ],
            'resolve' => fn (mixed $source, array $args, mixed $context): array => $this->start($args, $context),
        ];
        $event->setConfig($config);
    }

    /**
     * @param array{profile: string, ids: list<int>} $args
     *
     * @return array{run: string, total: int}
     */
    private function start(array $args, mixed $context): array
    {
        $configuration = KeyConfiguration::of($context['configuration'] ?? null);
        $profile = $this->profiles->find($args['profile'], $configuration);
        $visibleIds = array_map(
            static fn (Concrete $object): int => (int) $object->getId(),
            $this->readiness->visibleObjects($profile, $args['ids'])
        );

        return $this->runs->start($profile, (string) $configuration->getName(), $visibleIds);
    }
}
