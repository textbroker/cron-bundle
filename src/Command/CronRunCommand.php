<?php

declare(strict_types=1);

namespace MH1\CronBundle\Command;

use MH1\CronBundle\Service\CronJobServiceInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'mh1:cron:run', description: 'runs scheduled cron jobs')]
final class CronRunCommand extends Command
{
    public function __construct(private readonly CronJobServiceInterface $cronJobService)
    {
        parent::__construct();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->cronJobService->execute();

        return Command::SUCCESS;
    }
}
