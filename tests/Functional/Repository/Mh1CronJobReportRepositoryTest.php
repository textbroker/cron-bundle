<?php

declare(strict_types=1);

namespace MH1\CronBundle\Tests\Functional\Repository;

use MH1\CronBundle\Entity\Mh1CronJob;
use MH1\CronBundle\Entity\Mh1CronJobReport;
use MH1\CronBundle\Repository\Mh1CronJobReportRepository;
use MH1\CronBundle\Tests\Functional\DatabaseTestCase;

final class Mh1CronJobReportRepositoryTest extends DatabaseTestCase
{
    public function testJobWithoutReportsHasNoLastExecution(): void
    {
        $job = $this->createJob('10 23 * * *', true);
        $this->store();

        self::assertNull($this->repository()->findLastExecutionByJob($this->reloadJob($job->getId())));
    }

    /**
     * The run that started first ended last.
     */
    public function testLastExecutionIsTheOneThatStartedLast(): void
    {
        $job = $this->createJob('10 23 * * *', true);
        $this->createReport($job, '2026-12-09 23:10:00', '2026-12-11 01:00:00');
        $startedLast = $this->createReport($job, '2026-12-10 23:10:00', '2026-12-10 23:13:00');
        $this->createReport($this->createJob('10 23 * * *', true), '2026-12-11 23:10:00', '2026-12-11 23:13:00');
        $this->store();

        $lastExecution = $this->repository()->findLastExecutionByJob($this->reloadJob($job->getId()));

        self::assertNotNull($lastExecution);
        self::assertSame($startedLast->getId(), $lastExecution->getId());
    }

    /**
     * The open run started last, and of the finished ones the one that started first ended last.
     */
    public function testLastFinishedExecutionIsTheOneThatEndedLast(): void
    {
        $job = $this->createJob('10 23 * * *', true);
        $endedLast = $this->createReport($job, '2026-12-09 23:10:00', '2026-12-11 01:00:00');
        $this->createReport($job, '2026-12-10 23:10:00', '2026-12-10 23:13:00');
        $this->createReport($job, '2026-12-11 23:10:00', null);
        $this->createReport($this->createJob('10 23 * * *', true), '2026-12-11 23:10:00', '2026-12-12 23:13:00');
        $this->store();

        $lastFinished = $this->repository()->findLastFinishedExecutionByJob($this->reloadJob($job->getId()));

        self::assertNotNull($lastFinished);
        self::assertSame($endedLast->getId(), $lastFinished->getId());
    }

    public function testLastExecutionIsTheRunningOne(): void
    {
        $job = $this->createJob('10 23 * * *', true);
        $this->createReport($job, '2026-12-10 23:10:00', '2026-12-10 23:13:00');
        $running = $this->createReport($job, '2026-12-11 23:10:00', null);
        $this->store();

        $lastExecution = $this->repository()->findLastExecutionByJob($this->reloadJob($job->getId()));

        self::assertNotNull($lastExecution);
        self::assertSame($running->getId(), $lastExecution->getId());
        self::assertNull($lastExecution->getEndTime());
    }

    private function repository(): Mh1CronJobReportRepository
    {
        $repository = $this->entityManager->getRepository(Mh1CronJobReport::class);
        self::assertInstanceOf(Mh1CronJobReportRepository::class, $repository);

        return $repository;
    }
}
