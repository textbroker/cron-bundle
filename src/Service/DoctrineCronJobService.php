<?php

declare(strict_types=1);

namespace MH1\CronBundle\Service;

use Cron\CronExpression;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use MH1\CronBundle\Entity\Mh1CronJob;
use MH1\CronBundle\Entity\Mh1CronJobReport;
use MH1\CronBundle\Repository\Mh1CronJobReportRepository;
use MH1\CronBundle\Repository\Mh1CronJobRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\LockFactory;

final class DoctrineCronJobService extends AbstractCronJobService
{
    public function __construct(
        CronJobLogServiceInterface $cronJobLogService,
        private readonly EntityManagerInterface $entityManager,
        ClockInterface $clock,
        private readonly CronCommandHelperServiceInterface $commandHelperService,
        private readonly LockFactory $lockFactory,
        string $consolePath,
        int $checkInterval,
        ?string $executionTimeZone = null,
        ?string $phpExecutablePath = null,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        parent::__construct($cronJobLogService, $clock, $consolePath, $checkInterval, $executionTimeZone, $phpExecutablePath);
    }

    /**
     * @return list<Mh1CronJob>
     */
    #[\Override]
    public function getEnabledJobs(): array
    {
        /** @var Mh1CronJobRepository $repository */
        $repository = $this->entityManager->getRepository(Mh1CronJob::class);

        return $repository->findEnabledJobs();
    }

    /**
     * The jobs that are due, and the jobs set to execute stalled runs whose schedule had a run between an end time and
     * the given time. That end time is the one of the execution that started last.
     *
     * An execution without end time is one whose end the runner has not recorded (yet). While the lock its command
     * takes is held, the run goes on and the job does not run. A free lock means the command has ended, and the runner
     * that started it records the end at its next check of its processes. The reports of all such jobs are read again
     * after one wait for that check, so a call waits at most once. Still without end time then, the run was killed, and
     * the end time is the latest one of all the executions of the job. Commands that do not extend AbstractCronCommand
     * take no lock, so a run of theirs that goes on is treated the same way.
     *
     * @return list<Mh1CronJob>
     */
    #[\Override]
    public function getScheduledJobs(?DateTimeInterface $scheduleDateTime = null): array
    {
        $scheduleDateTime ??= $this->clock->now();
        /** @var Mh1CronJobReportRepository $reportRepository */
        $reportRepository = $this->entityManager->getRepository(Mh1CronJobReport::class);

        $jobs = $this->getEnabledJobs();
        $scheduled = [];
        $openReports = [];
        foreach ($jobs as $index => $job) {
            if ($this->shouldJobRun($job, $scheduleDateTime)) {
                $scheduled[$index] = true;
                continue;
            }

            $lastExecution = $job->isExecuteStalled() ? $reportRepository->findLastExecutionByJob($job) : null;
            if ($lastExecution === null) {
                continue;
            }

            $lastEndTime = $lastExecution->getEndTime();
            if ($lastEndTime !== null) {
                $scheduled[$index] = $this->scheduleHadARunBetween($job, $lastEndTime, $scheduleDateTime);
            } elseif (!$this->isCommandLocked($job)) {
                $openReports[$index] = $lastExecution;
            }
        }

        if ($openReports !== []) {
            $this->refreshOnceTheEndsAreRecorded($openReports);
        }

        foreach ($openReports as $index => $report) {
            $lastEndTime = $report->getEndTime() ?? $reportRepository->findLastFinishedExecutionByJob($jobs[$index])?->getEndTime();
            $scheduled[$index] = $lastEndTime !== null && $this->scheduleHadARunBetween($jobs[$index], $lastEndTime, $scheduleDateTime);
        }

        return array_values(array_filter($jobs, static fn (int $index): bool => $scheduled[$index] ?? false, \ARRAY_FILTER_USE_KEY));
    }

    private function scheduleHadARunBetween(Mh1CronJob $job, DateTimeInterface $endTime, DateTimeInterface $dateTime): bool
    {
        $cron = new CronExpression($job->getSchedule());

        return $cron->getNextRunDate($endTime, 0, false, $this->executionTimeZone) <= $dateTime;
    }

    /**
     * Whether a process holds the lock that AbstractCronCommand::execute() takes for the command of the job. A lock
     * store that throws counts as held, as the command could not take the lock either. The lock is released here and
     * not on destruction, which would call the failing store again outside this check.
     */
    private function isCommandLocked(Mh1CronJob $job): bool
    {
        $lockName = $this->commandHelperService->getLockName($job->getCommand());
        $lock = $this->lockFactory->createLock($lockName, autoRelease: false);
        try {
            if (!$lock->acquire()) {
                return true;
            }

            $lock->release();
        } catch (LockException $exception) {
            $this->logger->error('The lock store failed, so the cron job {command} is not started as a stalled job', [
                'job' => $job->getId()->toString(),
                'command' => $job->getCommand(),
                'lock' => $lockName,
                'exception' => $exception,
            ]);

            return true;
        }

        return false;
    }

    /**
     * Waits until the runners that started the commands of the reports have had the time to record their ends, then
     * reads the reports again: up to one check interval until a runner's next check, and one more for writing the end.
     * The reports are refreshed, as the entity manager would otherwise return the instances it already holds.
     *
     * @param array<Mh1CronJobReport> $reports
     */
    private function refreshOnceTheEndsAreRecorded(array $reports): void
    {
        $this->clock->sleep(2 * $this->checkInterval / 1_000_000);
        foreach ($reports as $report) {
            $this->entityManager->refresh($report);
        }
    }
}
