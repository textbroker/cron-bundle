<?php

declare(strict_types=1);

namespace MH1\CronBundle\Service;

use Cron\CronExpression;
use DateTimeInterface;
use InvalidArgumentException;
use MH1\CronBundle\Model\CronJobInterface;
use MH1\CronBundle\Model\CronJobProcess;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Process\Exception\RuntimeException;
use Symfony\Component\Process\Process;

abstract class AbstractCronJobService implements CronJobServiceInterface
{
    /**
     * microseconds
     */
    protected readonly int $checkInterval;

    protected readonly string $executionTimeZone;

    /**
     * @param string      $consolePath       path to bin/console, e.g. "/var/www/project/bin/console"
     * @param int         $checkInterval     milliseconds to wait between the checks whether a job is still running,
     *                                       greater than 1
     * @param string|null $executionTimeZone the time zone the schedules are read in, by default PHP's default one
     * @param string|null $phpExecutablePath the PHP binary that runs bin/console, e.g. "/usr/local/php/bin/php", by
     *                                       default bin/console runs on its own
     *
     * @throws InvalidArgumentException if the check interval is not greater than 1
     */
    public function __construct(
        protected readonly CronJobLogServiceInterface $cronJobLogService,
        protected readonly ClockInterface $clock,
        protected readonly string $consolePath,
        int $checkInterval,
        ?string $executionTimeZone = null,
        private readonly ?string $phpExecutablePath = null,
    ) {
        if ($checkInterval <= 1) {
            throw new InvalidArgumentException('checkInterval must be greater than 1 millisecond to prevent errors');
        }

        $this->checkInterval = $checkInterval * 1000;
        $this->executionTimeZone = $executionTimeZone ?? date_default_timezone_get();
    }

    #[\Override]
    public function execute(?iterable $cronJobs = null): void
    {
        $processes = [];
        foreach ($cronJobs ?? $this->getScheduledJobs() as $cronJob) {
            $report = $this->cronJobLogService->logStart($cronJob);

            $process = $this->createProcess($cronJob);
            try {
                $process->start();
            } catch (RuntimeException $exception) {
                $this->cronJobLogService->logEnd($report, Command::FAILURE, $exception->getMessage());
                continue;
            }

            $processes[] = new CronJobProcess($process, $report);
        }

        $this->checkRunning($processes);
    }

    public function createProcess(CronJobInterface $cronJob): Process
    {
        $processParts = [];
        if ($this->phpExecutablePath !== null && $this->phpExecutablePath !== '') {
            $processParts[] = $this->phpExecutablePath;
        }

        $processParts[] = $this->consolePath;
        $processParts[] = $cronJob->getCommand();

        return new Process($processParts);
    }

    /**
     * @return list<CronJobInterface>
     */
    public function getScheduledJobs(?DateTimeInterface $scheduleDateTime = null): array
    {
        $scheduleDateTime ??= $this->clock->now();

        return array_values(array_filter(
            $this->getEnabledJobs(),
            fn (CronJobInterface $job): bool => $this->shouldJobRun($job, $scheduleDateTime),
        ));
    }

    /**
     * @return array<CronJobInterface>
     */
    abstract public function getEnabledJobs(): array;

    protected function shouldJobRun(CronJobInterface $job, ?DateTimeInterface $dateTime = null): bool
    {
        $cron = new CronExpression($job->getSchedule());

        return $cron->isDue($dateTime ?? $this->clock->now(), $this->executionTimeZone);
    }

    /**
     * Waits until every process has finished and logs the end of each.
     *
     * @param list<CronJobProcess> $processes
     */
    protected function checkRunning(array $processes): void
    {
        $runningProcesses = [];

        foreach ($processes as $process) {
            if ($process->getProcess()->isRunning()) {
                $runningProcesses[] = $process;
                continue;
            }

            $this->cronJobLogService->logEnd(
                $process->getReport(),
                $process->getProcess()->getExitCode(),
                $process->getProcess()->getOutput() . PHP_EOL . PHP_EOL . $process->getProcess()->getErrorOutput()
            );
        }

        if ($runningProcesses !== []) {
            usleep($this->checkInterval);
            $this->checkRunning($runningProcesses);
        }
    }
}
