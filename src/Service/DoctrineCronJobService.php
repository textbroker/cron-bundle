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
     * A job that is not due runs if it is set to execute stalled runs and the schedule had a run between the end of
     * its last finished execution and the given time. The last execution is the one that started last. Without an
     * end time it either still runs or was killed: while the lock its command takes is held, the job does not run;
     * when the lock is free, the run is gone and the job is judged by its last finished execution. Commands that do
     * not extend AbstractCronCommand take no lock, so for them an execution without end time counts as gone.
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
     * Whether a process holds the lock that AbstractCronCommand::execute() takes for the command.
     */
    private function isCommandLocked(string $command): bool
    {
        $lock = $this->lockFactory->createLock($this->commandHelperService->getLockName($command));
        if (!$lock->acquire()) {
            return true;
        }

        $lock->release();

        return false;
    }
}
