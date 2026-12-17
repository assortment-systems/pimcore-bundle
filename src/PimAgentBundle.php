<?php

declare(strict_types=1);

// The PIM Agent bundle, installed inside a customer's Pimcore. It adds one read-only root field,
// pimAgentClassDefinition, to every Datahub GraphQL configuration, so the agent can read a
// class's field types, options and limits through the same endpoint and key it already uses.
// How to install it: README.md next to this directory.

namespace PimAgent\PimcoreBundle;

use PimAgent\PimcoreBundle\GraphQL\ClassDefinitionQuery;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

final class PimAgentBundle extends AbstractBundle
{
    public function loadExtension(
        array $config,
        ContainerConfigurator $container,
        ContainerBuilder $builder,
    ): void
    {
        // Autoconfigured, so Symfony subscribes it to Datahub's query-build event.
        $container->services()->set(ClassDefinitionQuery::class)->autoconfigure();
    }
}
