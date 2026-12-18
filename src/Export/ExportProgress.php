<?php

declare(strict_types=1);

namespace PimAgent\PimcoreBundle\Export;

use Pimcore\Model\DataObject\Concrete;

// What an ExportProfile reports each object's outcome through. Every call is written to the
// run record at once, so the agent sees progress while the export is still running.
final class ExportProgress
{
    /** @internal built by RunExportHandler for one run */
    public function __construct(
        private readonly ExportRuns $runs,
        private readonly string $runId,
    )
    {
    }

    /** The object reached the channel. */
    public function synced(Concrete $object): void
    {
        $this->runs->recordResult($this->runId, (int) $object->getId(), 'synced', null, null);
    }

    /** The object was left out on purpose; $message says why, in words a person reads. */
    public function skipped(Concrete $object, string $code, string $message): void
    {
        $this->runs->recordResult($this->runId, (int) $object->getId(), 'skipped', $code, $message);
    }

    /** The object did not reach the channel; $message says why, in words a person reads. */
    public function failed(Concrete $object, string $code, string $message): void
    {
        $this->runs->recordResult($this->runId, (int) $object->getId(), 'failed', $code, $message);
    }
}
