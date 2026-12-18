<?php

declare(strict_types=1);

namespace PimAgent\PimcoreBundle\Export;

use Pimcore\Bundle\DataHubBundle\GraphQL\Exception\ClientSafeException;
use Pimcore\Model\Tool\TmpStore;
use Symfony\Component\Messenger\MessageBusInterface;

// The record of each started export, kept in Pimcore's TmpStore for seven days: no table of
// our own. A run belongs to the profile and the Datahub configuration it was started through,
// and is read back only through both.
final class ExportRuns
{
    private const TAG = 'pim_agent_export';
    private const LIFETIME = 7 * 86400;
    private const RUN = '/^[0-9a-f]{32}$/';
    private const ERROR_LENGTH = 500;
    // How long a run whose message was delivered again may go without a sign of progress before
    // it is read as interrupted: its worker most likely died.
    private const ABANDONED_AFTER = 600;
    private const INTERRUPTED = 'The export was interrupted and has not been run again; start it again to send the remaining products.';

    public function __construct(private readonly MessageBusInterface $bus)
    {
    }

    /**
     * Records a run of the given objects and hands it to the Messenger worker. With no object
     * it dispatches nothing and the run is completed at once: a command given no ids may
     * export everything.
     *
     * @param list<int> $visibleIds
     *
     * @return array{run: string, total: int} keyed as PimAgentExportStart
     */
    public function start(ExportProfile $profile, string $configurationName, array $visibleIds): array
    {
        $runId = bin2hex(random_bytes(16));
        $total = count($visibleIds);
        $this->save($runId, [
            'profile' => $profile->id(),
            'configuration' => $configurationName,
            'status' => $total === 0 ? 'completed' : 'running',
            'ids' => $visibleIds,
            'total' => $total,
            'processed' => 0,
            'lastError' => null,
            'results' => [],
        ]);

        if ($total > 0) {
            try {
                $this->bus->dispatch(new RunExport($runId));
            } catch (\Throwable $exception) {
                $this->finish($runId, $exception->getMessage());

                throw $exception;
            }
        }

        return ['run' => $runId, 'total' => $total];
    }

    /**
     * The run, keyed as PimAgentExportRun without the SKUs; the same error whether it does not
     * exist, has expired, or belongs to another profile or configuration.
     *
     * @return array<string, mixed>
     */
    public function read(string $profileId, string $runId, string $configurationName): array
    {
        $record = $this->load($runId);
        if ($record === null
            || $record['profile'] !== $profileId
            || $record['configuration'] !== $configurationName
        ) {
            throw new ClientSafeException('export run not found: ' . $runId);
        }

        // A running run whose message came again and that has shown no progress since for
        // ABANDONED_AFTER seconds reads as interrupted. Derived here and never stored, so a worker
        // that is still sending sets the real result when it ends.
        $interrupted = $record['status'] === 'running'
            && TmpStore::get(self::key($runId) . '_redelivered') !== null
            && time() - (int) ($record['activeAt'] ?? 0) >= self::ABANDONED_AFTER;

        return [
            'run' => $runId,
            'profile' => $record['profile'],
            'status' => $interrupted ? 'failed' : $record['status'],
            'total' => $record['total'],
            'processed' => $record['processed'],
            'lastError' => $interrupted ? self::INTERRUPTED : $record['lastError'],
            'results' => $record['results'],
        ];
    }

    /** @return array<string, mixed>|null the raw record, for the worker */
    public function load(string $runId): ?array
    {
        if (preg_match(self::RUN, $runId) !== 1) {
            return null;
        }
        $data = TmpStore::get(self::key($runId))?->getData();

        return is_array($data) ? $data : null;
    }

    /**
     * Marks a running run as taken by a worker, before any export work. False when it was
     * already taken: Messenger delivered the message again after a worker died or ran past the
     * transport's redelivery timeout, and the run must not be sent a second time.
     */
    public function claim(string $runId): bool
    {
        $record = $this->load($runId);
        if ($record === null || $record['status'] !== 'running' || ($record['claimed'] ?? false) === true) {
            return false;
        }
        $record['claimed'] = true;
        $record['activeAt'] = time();
        $this->save($runId, $record);

        return true;
    }

    /**
     * Notes that Messenger delivered a claimed run's message again, under a key of its own: the
     * record stays the claiming worker's alone, so this write cannot undo one of its results.
     * read() reports the run as interrupted only once it has also shown no progress for
     * ABANDONED_AFTER seconds.
     */
    public function redelivered(string $runId): void
    {
        if (preg_match(self::RUN, $runId) === 1) {
            TmpStore::set(self::key($runId) . '_redelivered', true, self::TAG, self::LIFETIME);
        }
    }

    public function recordResult(
        string $runId,
        int $id,
        string $outcome,
        ?string $code,
        ?string $message,
    ): void
    {
        $record = $this->load($runId);
        if ($record === null) {
            return;
        }
        $record['results'][] = ['id' => $id, 'outcome' => $outcome, 'code' => $code, 'message' => $message];
        $record['processed'] = count($record['results']);
        $record['activeAt'] = time();
        $this->save($runId, $record);
    }

    /** Ends the run: failed with $error when given, otherwise by its results. */
    public function finish(string $runId, ?string $error): void
    {
        $record = $this->load($runId);
        if ($record === null) {
            return;
        }
        if ($error !== null) {
            $record['status'] = 'failed';
            $record['lastError'] = mb_substr($error, 0, self::ERROR_LENGTH);
        } else {
            $clean = array_filter($record['results'], static fn (array $result): bool => $result['outcome'] !== 'synced') === [];
            $record['status'] = $clean ? 'completed' : 'completed_with_errors';
        }
        $this->save($runId, $record);
    }

    /** @param array<string, mixed> $record */
    private function save(string $runId, array $record): void
    {
        TmpStore::set(self::key($runId), $record, self::TAG, self::LIFETIME);
    }

    private static function key(string $runId): string
    {
        return self::TAG . '_' . $runId;
    }
}
