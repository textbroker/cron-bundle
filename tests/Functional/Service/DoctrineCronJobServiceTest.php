<?php

declare(strict_types=1);

namespace MH1\CronBundle\Tests\Functional\Service;

use DateTimeImmutable;
use MH1\CronBundle\Entity\Mh1CronJob;
use MH1\CronBundle\Model\CronJobInterface;
use MH1\CronBundle\Service\CronJobLogServiceInterface;
use MH1\CronBundle\Service\DoctrineCronJobService;
use MH1\CronBundle\Tests\Functional\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class DoctrineCronJobServiceTest extends DatabaseTestCase
{
    use ClockSensitiveTrait;

    public function testDueJobsAreScheduled(): void
    {
        self::mockTime('2026-12-11 10:30:00 UTC');
        $everyMinute = $this->createJob('* * * * *', false);
        $thisHour = $this->createJob('* 10 * * *', false);
        $this->createJob('* 12 * * *', false);
        $this->createJob('* * * * *', false, false);
        $this->store();

        self::assertSame([$everyMinute->getId()->toString(), $thisHour->getId()->toString()], $this->ids($this->service()->getScheduledJobs()));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideTimeZones(): iterable
    {
        yield 'the schedule in UTC' => ['UTC', false];
        yield 'the schedule in Los Angeles' => ['America/Los_Angeles', true];
    }

    #[DataProvider('provideTimeZones')]
    public function testScheduleIsReadInTheExecutionTimeZone(string $executionTimeZone, bool $expectedDue): void
    {
        // 10:30 in Los Angeles
        $this->createJob('30 10 * * *', false);
        $this->store();

        $service = new DoctrineCronJobService(
            self::createStub(CronJobLogServiceInterface::class),
            $this->entityManager,
            new MockClock(),
            '',
            1000,
            $executionTimeZone,
        );

        self::assertCount($expectedDue ? 1 : 0, $service->getScheduledJobs(new DateTimeImmutable('2026-12-11 18:30:00 UTC')));
    }

    public function testStalledJobRunsWhenItMissedARun(): void
    {
        self::mockTime('2026-12-11 10:30:00 UTC');
        $stalled = $this->createJob('* 12 * * *', true);
        $this->createReport($stalled, '2026-12-06 12:00:00', '2026-12-06 12:01:00');
        $notStalled = $this->createJob('* 12 * * *', false);
        $this->createReport($notStalled, '2026-12-06 12:00:00', '2026-12-06 12:01:00');
        $this->store();

        self::assertSame([$stalled->getId()->toString()], $this->ids($this->service()->getScheduledJobs()));
    }

    public function testStalledJobThatNeverRanIsNotStarted(): void
    {
        self::mockTime('2026-12-11 10:30:00 UTC');
        $this->createJob('* 12 * * *', true);
        $this->store();

        self::assertSame([], $this->ids($this->service()->getScheduledJobs()));
    }

    public function testStalledJobThatMissedNoRunIsNotStarted(): void
    {
        self::mockTime('2026-12-11 10:30:00 UTC');
        $job = $this->createJob('0 12 * * *', true);
        $this->createReport($job, '2026-12-10 12:00:00', '2026-12-10 12:01:00');
        $this->store();

        self::assertSame([], $this->ids($this->service()->getScheduledJobs()));
    }

    public function testStalledJobIsNotStartedWhileItStillRuns(): void
    {
        self::mockTime('2026-12-11 23:11:00 UTC');
        $job = $this->createJob('10 23 * * *', true);
        $this->createReport($job, '2026-12-10 23:10:00', '2026-12-10 23:13:00');
        $this->createReport($job, '2026-12-11 23:10:00', null);
        $this->store();

        self::assertSame([], $this->ids($this->service()->getScheduledJobs()));
    }

    public function testStalledJobWhoseLastRunFinishedStartsAgain(): void
    {
        self::mockTime('2026-12-11 23:11:00 UTC');
        $job = $this->createJob('10 23 * * *', true);
        $this->createReport($job, '2026-12-09 23:10:00', '2026-12-09 23:13:00');
        $this->createReport($job, '2026-12-10 23:10:00', '2026-12-10 23:13:00');
        $this->store();

        self::assertSame([$job->getId()->toString()], $this->ids($this->service()->getScheduledJobs()));
    }

    private function service(): DoctrineCronJobService
    {
        $service = self::getContainer()->get('mh1.cronjob.service');
        self::assertInstanceOf(DoctrineCronJobService::class, $service);

        return $service;
    }

    /**
     * @param list<CronJobInterface> $jobs
     *
     * @return list<string>
     */
    private function ids(array $jobs): array
    {
        $ids = [];
        foreach ($jobs as $job) {
            self::assertInstanceOf(Mh1CronJob::class, $job);
            $ids[] = $job->getId()->toString();
        }

        return $ids;
    }
}
