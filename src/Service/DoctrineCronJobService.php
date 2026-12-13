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
     * The due jobs, plus the jobs with executeStalled whose schedule had a slot between the end of their last
     * execution, the one that started last, and the given time.
     *
     * A last execution without end time is still running while its command holds its lock, and the job is not started
     * as stalled. A free lock means the command has ended and its runner records the end at its next check, so the
     * reports of all such jobs are read again after a single wait per call. A report still without end time belongs
     * to a killed run: the job is judged by its latest recorded end time, and is not started if there is none.
     * Commands that do not extend AbstractCronCommand take no lock, so a run of theirs that is still going counts as
     * killed.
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
     * Whether a process holds the lock AbstractCronCommand::execute() takes for the job's command. A failing lock
     * store counts as held, as the command cannot take the lock either. autoRelease is off, so the destructor does not
     * call a failing store again outside the try.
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
     * Sleeps two check intervals, up to one until the runner's next check of its processes and one for writing the
     * end, then refreshes the reports: a query would return the instances the entity manager already holds.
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
