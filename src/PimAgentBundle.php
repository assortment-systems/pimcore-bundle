<?php

declare(strict_types=1);

// The PIM Agent bundle, installed inside a customer's Pimcore. It adds to every Datahub GraphQL
// configuration the class-definition query (pimAgentClassDefinition) and the export profiles
// (pimAgentExportProfiles, pimAgentExportReadiness, pimAgentExportRun, pimAgentStartExport), so
// the agent reads a class's field types and runs the customer's own exports through the same
// endpoint and key it already uses. How to install and configure it: README.md next to this
// directory.

namespace PimAgent\PimcoreBundle;

use PimAgent\PimcoreBundle\Export\CommandExportProfile;
use PimAgent\PimcoreBundle\Export\ExportProfile;
use PimAgent\PimcoreBundle\Export\ExportProfiles;
use PimAgent\PimcoreBundle\Export\ExportRuns;
use PimAgent\PimcoreBundle\Export\ReadinessChecker;
use PimAgent\PimcoreBundle\Export\RunExport;
use PimAgent\PimcoreBundle\Export\RunExportHandler;
use PimAgent\PimcoreBundle\GraphQL\ClassDefinitionQuery;
use PimAgent\PimcoreBundle\GraphQL\ExportMutation;
use PimAgent\PimcoreBundle\GraphQL\ExportQueries;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

final class PimAgentBundle extends AbstractBundle
{
    private const PROFILE_TAG = 'pim_agent.export_profile';
    private const DEFAULT_TRANSPORT = 'pimcore_core';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('export_transport')
                    ->info('The Messenger transport export runs are sent to; a worker must consume it.')
                    ->defaultValue(self::DEFAULT_TRANSPORT)
                    ->cannotBeEmpty()
                ->end()
                ->arrayNode('export_profiles')
                    ->info('The customer\'s own exports PIM Agent may check and start, keyed by id.')
                    ->useAttributeAsKey('id')
                    // Ids are shown to the agent as they are written: keep "a-b" from becoming "a_b".
                    ->normalizeKeys(false)
                    ->validate()
                        ->always(static function (array $profiles): array {
                            foreach (array_keys($profiles) as $id) {
                                if (preg_match(ExportProfiles::ID_PATTERN, (string) $id) !== 1) {
                                    throw new \InvalidArgumentException(
                                        ExportProfiles::invalidIdMessage((string) $id)
                                    );
                                }
                            }

                            return $profiles;
                        })
                    ->end()
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('name')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('type')->defaultValue('pimcore_export')->cannotBeEmpty()->end()
                            ->scalarNode('type_label')->defaultValue('Pimcore export')->cannotBeEmpty()->end()
                            ->scalarNode('class')->isRequired()->cannotBeEmpty()->end()
                            ->arrayNode('datahub_configurations')
                                ->isRequired()
                                ->requiresAtLeastOneElement()
                                ->scalarPrototype()->cannotBeEmpty()->end()
                            ->end()
                            ->arrayNode('required_fields')->scalarPrototype()->cannotBeEmpty()->end()->end()
                            ->arrayNode('languages')->scalarPrototype()->cannotBeEmpty()->end()->end()
                            ->scalarNode('command')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('ids_option')->defaultValue('ids')->cannotBeEmpty()->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        // Routing belongs to the framework's configuration, which is built before this bundle's
        // own, so the transport is read from the raw pim_agent configs; the last one set wins.
        $transport = self::DEFAULT_TRANSPORT;
        foreach ($builder->getExtensionConfig('pim_agent') as $config) {
            if (is_string($config['export_transport'] ?? null) && $config['export_transport'] !== '') {
                $transport = $config['export_transport'];
            }
        }
        $builder->prependExtensionConfig('framework', [
            'messenger' => ['routing' => [RunExport::class => $transport]],
        ]);
    }

    public function loadExtension(
        array $config,
        ContainerConfigurator $container,
        ContainerBuilder $builder,
    ): void
    {
        $services = $container->services();
        // Autoconfigured, so Symfony subscribes them to Datahub's query- and mutation-build events.
        $services->set(ClassDefinitionQuery::class)->autoconfigure();
        $services->set(ExportQueries::class)->autowire()->autoconfigure();
        $services->set(ExportMutation::class)->autowire()->autoconfigure();

        $services->set(ExportProfiles::class)->args([tagged_iterator(self::PROFILE_TAG)]);
        $services->set(ReadinessChecker::class);
        $services->set(ExportRuns::class)->autowire();
        // Autoconfigured, so #[AsMessageHandler] registers it with Messenger.
        $services->set(RunExportHandler::class)->autowire()->autoconfigure();

        // A customer's own profile is any service implementing ExportProfile.
        $builder->registerForAutoconfiguration(ExportProfile::class)->addTag(self::PROFILE_TAG);
        foreach ($config['export_profiles'] as $id => $profile) {
            $services->set('pim_agent.export_profile.' . $id, CommandExportProfile::class)
                ->args([
                    (string) $id,
                    $profile['name'],
                    $profile['type'],
                    $profile['type_label'],
                    $profile['class'],
                    $profile['datahub_configurations'],
                    $profile['required_fields'],
                    $profile['languages'],
                    $profile['command'],
                    $profile['ids_option'],
                    service('kernel'),
                ])
                ->tag(self::PROFILE_TAG);
        }
    }
}
