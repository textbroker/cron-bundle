<?php

declare(strict_types=1);

namespace MH1\CronBundle\Service;

use MH1\CronBundle\Command\AbstractCronCommand;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

final class CronCommandHelperService implements CronCommandHelperServiceInterface
{
    private ?LockInterface $lock = null;

    public function __construct(
        private readonly LockFactory $lockFactory,
        private readonly string $lockPrefix = '',
    ) {
    }

    #[\Override]
    public function trackCommandIsLocked(OutputInterface $output, string $name): int
    {
        $output->writeln('The command is already running in another process.');

        return AbstractCronCommand::SKIPPED;
    }

    #[\Override]
    public function lockCommand(string $name): bool
    {
        $this->lock = $this->lockFactory->createLock($this->getLockName($name));

        return $this->lock->acquire();
    }

    #[\Override]
    public function releaseCommand(): void
    {
        $this->lock?->release();
    }

    #[\Override]
    public function getLockName(string $name): string
    {
        return $this->lockPrefix . $name;
    }
}
