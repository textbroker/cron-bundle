<?php

declare(strict_types=1);

namespace MH1\CronBundle\Tests\Functional;

use MH1\CronBundle\Command\AbstractCronCommand;
use MH1\CronBundle\Service\CronCommandHelperServiceInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A job for the runner: notes its start in a file and sleeps until the test creates the release file, for at most
 * 30 seconds. It holds the command lock while it runs, like every command that extends AbstractCronCommand.
 */
#[AsCommand(name: 'test:sleep')]
final class SleepCommand extends AbstractCronCommand
{
    private const int MAX_SECONDS = 30;

    public function __construct(
        CronCommandHelperServiceInterface $helperService,
        #[Autowire(param: 'kernel.cache_dir')] private readonly string $cacheDir,
    ) {
        parent::__construct($helperService);
    }

    public static function startedFile(string $cacheDir): string
    {
        return $cacheDir . '/sleep-started.log';
    }

    public static function releaseFile(string $cacheDir): string
    {
        return $cacheDir . '/sleep-release';
    }

    #[\Override]
    protected function executeCronCommand(InputInterface $input, OutputInterface $output): int
    {
        file_put_contents(self::startedFile($this->cacheDir), getmypid() . \PHP_EOL, \FILE_APPEND | \LOCK_EX);

        $releaseFile = self::releaseFile($this->cacheDir);
        $deadline = microtime(true) + self::MAX_SECONDS;
        while (!file_exists($releaseFile)) {
            if (microtime(true) > $deadline) {
                $output->writeln('not released');

                return Command::FAILURE;
            }

            usleep(50_000);
            clearstatcache(true, $releaseFile);
        }

        $output->writeln('released');

        return Command::SUCCESS;
    }
}
