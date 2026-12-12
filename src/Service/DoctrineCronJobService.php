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
use Psr\Clock\ClockInterface;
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
     * and the given time. That end time is the one of the execution that started last. An execution without end time
     * either still runs or was killed: while the lock its command takes is held, the job does not run; when the lock
     * is free, the run is gone and the end time is the latest one of all its executions. Commands that do not extend
     * AbstractCronCommand take no lock, so for them an execution without end time counts as gone.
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
            if ($this->isCommandLocked($job->getCommand())) {
                return false;
            }

            $lastEndTime = $reportRepository->findLastFinishedExecutionByJob($job)?->getEndTime();
            if ($lastEndTime === null) {
                return false;
            }
        }

        $cron = new CronExpression($job->getSchedule());

        return $cron->getNextRunDate($lastEndTime, 0, false, $this->executionTimeZone) <= $dateTime;
    }

    /**
     * Whether a process holds the lock that AbstractCronCommand::execute() takes for the command. A lock store that
     * fails counts as held, as the command could not take the lock either; the lock component logs the failure. The
     * lock is released here and not on destruction, which would call the failing store again outside this check.
     */
    private function isCommandLocked(string $command): bool
    {
        $lock = $this->lockFactory->createLock($this->commandHelperService->getLockName($command), autoRelease: false);
        try {
            if (!$lock->acquire()) {
                return true;
            }

            $lock->release();
        } catch (LockException) {
            return true;
        }

        return false;
    }
}
