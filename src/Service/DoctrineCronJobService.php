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

final class DoctrineCronJobService extends AbstractCronJobService
{
    public function __construct(
        CronJobLogServiceInterface $cronJobLogService,
        private readonly EntityManagerInterface $entityManager,
        ClockInterface $clock,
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
     * its last execution and the given time.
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
        $lastEndTime = $reportRepository->findLastExecutionByJob($job)?->getEndTime();

        // no execution yet, or the last one has not finished
        if ($lastEndTime === null) {
            return false;
        }

        $cron = new CronExpression($job->getSchedule());

        return $cron->getNextRunDate($lastEndTime, 0, false, $this->executionTimeZone) <= $dateTime;
    }
}
