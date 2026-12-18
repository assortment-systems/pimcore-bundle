<?php

declare(strict_types=1);

namespace PimAgent\PimcoreBundle\Export;

use Pimcore\Model\DataObject\Concrete;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

// Runs one export in the Messenger worker: the objects recorded at start, through the profile.
// Once it has claimed a run it never throws, so Messenger does not retry a run that may already
// have sent something; a failure is written to the run record instead.
#[AsMessageHandler]
final class RunExportHandler
{
    public function __construct(
        private readonly ExportRuns $runs,
        private readonly ExportProfiles $profiles,
    )
    {
    }

    public function __invoke(RunExport $message): void
    {
        $runId = $message->runId;
        $run = $this->runs->load($runId);
        if ($run === null || $run['status'] !== 'running') {
            return;
        }
        // A run is claimed before any export work. A message that finds it already claimed was
        // delivered again: a person confirmed this export once, so it is never run again. Its
        // worker may still be sending it (an export longer than the transport's redelivery
        // timeout), so the record is only marked; ExportRuns::read() decides when it counts as
        // interrupted.
        if (!$this->runs->claim($runId)) {
            $this->runs->redelivered($runId);

            return;
        }

        try {
            $profile = $this->profiles->byId($run['profile']);
            if ($profile === null) {
                throw new \RuntimeException('The export profile ' . $run['profile'] . ' no longer exists.');
            }

            $objects = [];
            foreach ($run['ids'] as $id) {
                $object = Concrete::getById($id, ['force' => true]);
                if ($object instanceof Concrete && $object->getClassName() === $profile->className()) {
                    $objects[] = $object;
                } else {
                    $this->runs->recordResult($runId, $id, 'skipped', 'not_found', 'The object no longer exists.');
                }
            }
            if ($objects !== []) {
                $profile->export($objects, new ExportProgress($this->runs, $runId));
            }
            $this->runs->finish($runId, null);
        } catch (\Throwable $exception) {
            $this->runs->finish($runId, $exception->getMessage());
        }
    }
}
