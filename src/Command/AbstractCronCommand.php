<?php

declare(strict_types=1);

namespace MH1\CronBundle\Command;

use MH1\CronBundle\Service\CronCommandHelperServiceInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Only one instance of the command runs at a time, guarded by a lock. Another instance exits with SKIPPED instead.
 */
abstract class AbstractCronCommand extends Command
{
    public const int SKIPPED = 19;

    public function __construct(protected readonly CronCommandHelperServiceInterface $helperService, ?string $name = null)
    {
        parent::__construct($name);
    }

    #[\Override]
    final protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = $this->getName() ?? '';
        // if command lock can be acquired => not running currently
        if ($this->helperService->lockCommand($name)) {
            return $this->executeCronCommand($input, $output);
        }

        return $this->helperService->trackCommandIsLocked($output, $name);
    }

    abstract protected function executeCronCommand(InputInterface $input, OutputInterface $output): int;
}
