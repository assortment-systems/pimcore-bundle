<?php

declare(strict_types=1);

namespace PimAgent\PimcoreBundle\Export;

use Pimcore\Model\DataObject\Concrete;

// One of the customer's own exports, as PIM Agent sees it: a channel it can check products
// against and start. Most profiles are configured under pim_agent.export_profiles and run a
// console command (CommandExportProfile). A service implementing this interface is a profile
// too: it is tagged pim_agent.export_profile by autoconfiguration. See README.md.
interface ExportProfile
{
    /** A stable id, [a-z0-9_-]{1,64}, unique among all profiles. */
    public function id(): string;

    /** The name a person reads. */
    public function name(): string;

    /** A machine-readable kind of channel, e.g. "pimcore_export". */
    public function type(): string;

    /** The kind of channel in words, e.g. "Pimcore export". */
    public function typeLabel(): string;

    /** The data-object class this profile exports. */
    public function className(): string;

    /** @return list<string> the Datahub configurations whose keys may see and start this profile */
    public function datahubConfigurations(): array;

    /** @return list<string> the fields that must hold a value before an object is exported */
    public function requiredFields(): array;

    /** @return list<string> the languages a localized required field is checked in; empty means every valid language */
    public function languages(): array;

    /** @return list<ExportIssue> what keeps the whole profile from running, independent of any object */
    public function channelIssues(): array;

    /** @return list<ExportIssue> this profile's own checks on one object, after the built-in ones */
    public function issues(Concrete $object): array;

    /**
     * Exports the objects; runs in the Messenger worker. Report each object through $progress.
     * A throw marks the whole run failed with the throwable's message.
     *
     * @param list<Concrete> $objects
     */
    public function export(array $objects, ExportProgress $progress): void;
}
