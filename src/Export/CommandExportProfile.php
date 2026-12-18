<?php

declare(strict_types=1);

namespace PimAgent\PimcoreBundle\Export;

use Pimcore\Console\Application;
use Pimcore\Model\DataObject\Concrete;
use Symfony\Bundle\FrameworkBundle\Console\Application as CommandRegistry;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpKernel\KernelInterface;

// A profile from one pim_agent.export_profiles entry: the customer's own console command, the
// way most Pimcore exports run from cron. The command runs in-process in the Messenger worker,
// never through a shell, with the object ids in one option as a comma-separated list.
final class CommandExportProfile implements ExportProfile
{
    // How much of a failed command's output the run record keeps.
    private const OUTPUT_TAIL = 450;

    private ?Application $application = null;

    /**
     * @param list<string> $datahubConfigurations
     * @param list<string> $requiredFields
     * @param list<string> $languages
     */
    public function __construct(
        private readonly string $id,
        private readonly string $name,
        private readonly string $type,
        private readonly string $typeLabel,
        private readonly string $className,
        private readonly array $datahubConfigurations,
        private readonly array $requiredFields,
        private readonly array $languages,
        private readonly string $command,
        private readonly string $idsOption,
        private readonly KernelInterface $kernel,
    )
    {
    }

    public function id(): string
    {
        return $this->id;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function type(): string
    {
        return $this->type;
    }

    public function typeLabel(): string
    {
        return $this->typeLabel;
    }

    public function className(): string
    {
        return $this->className;
    }

    public function datahubConfigurations(): array
    {
        return $this->datahubConfigurations;
    }

    public function requiredFields(): array
    {
        return $this->requiredFields;
    }

    public function languages(): array
    {
        return $this->languages;
    }

    public function channelIssues(): array
    {
        if ((new CommandRegistry($this->kernel))->has($this->command)) {
            return [];
        }

        return [new ExportIssue(
            'other',
            true,
            null,
            'The export command ' . $this->command . ' is not registered in this Pimcore.'
        )];
    }

    public function issues(Concrete $object): array
    {
        return [];
    }

    public function export(array $objects, ExportProgress $progress): void
    {
        $ids = implode(',', array_map(static fn (Concrete $object): int => (int) $object->getId(), $objects));
        $input = new ArrayInput(['command' => $this->command, '--' . $this->idsOption => $ids]);
        $input->setInteractive(false);
        $output = new BufferedOutput();

        $exitCode = $this->application()->run($input, $output);
        if ($exitCode !== 0) {
            $tail = trim($output->fetch());
            if (mb_strlen($tail) > self::OUTPUT_TAIL) {
                $tail = '…' . mb_substr($tail, -self::OUTPUT_TAIL);
            }

            throw new \RuntimeException(
                'The export command ' . $this->command . ' exited with ' . $exitCode . ': ' . $tail
            );
        }

        foreach ($objects as $object) {
            $progress->synced($object);
        }
    }

    // Pimcore's own console application, not Symfony's: Pimcore registers listeners on the shared
    // event dispatcher that read its global options (--maintenance-mode, --ignore-maintenance-mode),
    // and only its application defines them. Its constructor also sets the process locale and adds
    // those listeners again, so it is built only here, in the worker, once per profile instance,
    // never in a readiness request (channelIssues() asks Symfony's). Pimcore marks the class
    // @internal: check this on a Pimcore upgrade.
    private function application(): Application
    {
        if ($this->application === null) {
            $this->application = new Application($this->kernel);
            $this->application->setAutoExit(false);
        }

        return $this->application;
    }
}
