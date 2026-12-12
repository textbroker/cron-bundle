<?php

declare(strict_types=1);

namespace MH1\CronBundle\Service;

use Cron\CronExpression;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use MH1\CronBundle\Entity\Mh1CronJob;
use MH1\CronBundle\Entity\Mh1CronJobReport;
use MH1\CronBundle\Model\CronJobInterface;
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
     * A job that is not due runs if it is set to execute stalled runs and its schedule had a run between an end time
     * and the given time. That end time is the one of the execution that started last.
     *
     * An execution without end time is one whose end the runner has not recorded (yet). While the lock its command
     * takes is held, the run goes on and the job does not run. A free lock means the command has ended, and the runner
     * that started it records the end at its next check of its processes, so the report is read again once that check
     * had its time. Still without end time then, the run was killed, and the end time is the latest one of all the
     * executions of the job. Commands that do not extend AbstractCronCommand take no lock, so a run of theirs that
     * goes on is treated the same way.
     */
    #[\Override]
    protected function shouldJobRun(CronJobInterface $job, ?DateTimeInterface $dateTime = null): bool
    {
        $dateTime ??= $this->clock->now();

        if (parent::shouldJobRun($job, $dateTime)) {
            return true;
        }

        if (!$job instanceof Mh1CronJob || !$job->isExecuteStalled()) {
            return false;
        }

        /** @var Mh1CronJobReportRepository $reportRepository */
        $reportRepository = $this->entityManager->getRepository(Mh1CronJobReport::class);
        $lastExecution = $reportRepository->findLastExecutionByJob($job);
        if ($lastExecution === null) {
            return false;
        }

        $lastEndTime = $lastExecution->getEndTime();
        if ($lastEndTime === null) {
            if ($this->isCommandLocked($job)) {
                return false;
            }

            $lastEndTime = $this->waitForEndTime($lastExecution)
                ?? $reportRepository->findLastFinishedExecutionByJob($job)?->getEndTime();
            if ($lastEndTime === null) {
                return false;
            }
        }

        $cron = new CronExpression($job->getSchedule());

        return $cron->getNextRunDate($lastEndTime, 0, false, $this->executionTimeZone) <= $dateTime;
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
     * The end time of the report once the runner that started its command has had the time to record it: up to one
     * check interval until the runner's next check, and one more for writing the end. The report is refreshed, as the
     * entity manager would otherwise return the instance it already holds.
     */
    private function waitForEndTime(Mh1CronJobReport $report): ?DateTimeInterface
    {
        $this->clock->sleep(2 * $this->checkInterval / 1_000_000);
        $this->entityManager->refresh($report);

        return $report->getEndTime();
    }
}
