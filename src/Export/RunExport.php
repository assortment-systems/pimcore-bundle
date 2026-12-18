<?php

declare(strict_types=1);

namespace PimAgent\PimcoreBundle\Export;

// The Messenger message that runs one recorded export in the worker. Routed to the transport
// named by pim_agent.export_transport (pimcore_core by default).
final class RunExport
{
    public function __construct(public readonly string $runId)
    {
    }
}
