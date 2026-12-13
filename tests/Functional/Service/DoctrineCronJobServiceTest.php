<?php

declare(strict_types=1);

namespace MH1\CronBundle\Tests\Functional\Service;

use DateTimeImmutable;
use MH1\CronBundle\Entity\Mh1CronJob;
use MH1\CronBundle\Model\CronJobInterface;
use MH1\CronBundle\Service\CronCommandHelperService;
use MH1\CronBundle\Service\CronCommandHelperServiceInterface;
use MH1\CronBundle\Service\CronJobLogServiceInterface;
use MH1\CronBundle\Service\DoctrineCronJobService;
use MH1\CronBundle\Tests\Functional\DatabaseTestCase;
use MH1\CronBundle\Tests\Functional\SleepCallbackClock;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LogLevel;
use RuntimeException;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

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
        // 18:30 UTC, the time checked below, is 10:30 in Los Angeles
        $this->createJob('30 10 * * *', false);
        $this->store();

        $lockFactory = new LockFactory(new InMemoryStore());
        $service = new DoctrineCronJobService(
            self::createStub(CronJobLogServiceInterface::class),
            $this->entityManager,
            new MockClock(),
            new CronCommandHelperService($lockFactory),
            $lockFactory,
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
        $clock = self::mockTime('2026-12-11 23:11:00 UTC');
        $job = $this->createJob('10 23 * * *', true);
        $this->createReport($job, '2026-12-10 23:10:00', '2026-12-10 23:13:00');
        $this->createReport($job, '2026-12-11 23:10:00', null);
        $this->store();
        $this->lockAsTheRunningCommand('test:sleep');

        self::assertSame([], $this->ids($this->service()->getScheduledJobs()));
        self::assertSame('2026-12-11 23:11:00.000000', $clock->now()->format('Y-m-d H:i:s.u'), 'the service waited');
    }

    /**
     * The command has released its lock, and the report is still open after the wait: the run was killed, and the job
     * is judged by the run before it. Judged by the start of the killed run, it would not start.
     */
    public function testStalledJobWhoseRunWasKilledStartsAgain(): void
    {
        self::mockTime('2026-12-11 23:11:00 UTC');
        $job = $this->createJob('10 23 * * *', true);
        $this->createReport($job, '2026-12-10 23:10:00', '2026-12-10 23:13:00');
        $this->createReport($job, '2026-12-11 23:10:00', null);
        $this->store();

        self::assertSame([$job->getId()->toString()], $this->ids($this->service()->getScheduledJobs()));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideEndTimesRecordedWhileTheServiceWaits(): iterable
    {
        // Judged by the start of the run or by the end of the run before it, the 10:00 slot would count as missed
        yield 'an end after the last slot' => ['2026-12-11 10:29:59', false];
        // Without refresh() the entity manager keeps the report without end time, and the job would not start
        yield 'an end before the last slot' => ['2026-12-11 09:30:00', true];
    }

    /**
     * The command has released its lock, and the runner that started it records the end time while the service waits.
     * The job is judged by that end time.
     */
    #[DataProvider('provideEndTimesRecordedWhileTheServiceWaits')]
    public function testStalledJobIsJudgedByTheEndTimeRecordedWhileTheServiceWaits(string $endTime, bool $expectedStarted): void
    {
        $job = $this->createJob('0 * * * *', true);
        $this->createReport($job, '2026-12-11 08:00:00', '2026-12-11 08:05:00');
        $open = $this->createReport($job, '2026-12-11 09:00:00', null);
        $this->store();
        $connection = $this->entityManager->getConnection();
        // The runner writes the end in a process of its own, past this entity manager
        Clock::set(new SleepCallbackClock(
            new MockClock('2026-12-11 10:30:00 UTC'),
            static function () use ($connection, $open, $endTime): void {
                $connection->update('mh1_cron_job_report', ['end_time' => $endTime, 'exit_code' => 0], ['id' => $open->getId()]);
            },
        ));

        self::assertCount($expectedStarted ? 1 : 0, $this->service()->getScheduledJobs());
    }

    /**
     * Both commands have released their locks, and their runners record both end times during the one wait. The
     * entity manager still holds both reports without end time, so each job sees its end time only by refreshing its
     * report. The hourly run ended at 09:30, before the 10:00 slot; the other one at 10:25, after its 10:20 slot.
     * Judged by each other's end time, both answers would turn.
     */
    public function testStalledJobsWithoutEndTimeShareOneWait(): void
    {
        $hourly = $this->createJob('0 * * * *', true);
        $hourlyReport = $this->createReport($hourly, '2026-12-11 09:00:00', null);
        $twentyPast = $this->createJob('20 * * * *', true);
        $twentyPastReport = $this->createReport($twentyPast, '2026-12-11 09:20:00', null);
        $this->entityManager->flush();
        $connection = $this->entityManager->getConnection();
        $sleeps = 0;
        Clock::set(new SleepCallbackClock(
            new MockClock('2026-12-11 10:30:00 UTC'),
            static function () use ($connection, $hourlyReport, $twentyPastReport, &$sleeps): void {
                ++$sleeps;
                $connection->update('mh1_cron_job_report', ['end_time' => '2026-12-11 09:30:00', 'exit_code' => 0], ['id' => $hourlyReport->getId()]);
                $connection->update('mh1_cron_job_report', ['end_time' => '2026-12-11 10:25:00', 'exit_code' => 0], ['id' => $twentyPastReport->getId()]);
            },
        ));

        self::assertSame([$hourly->getId()->toString()], $this->ids($this->service()->getScheduledJobs()));
        self::assertSame(1, $sleeps, 'waits');
        self::assertSame('2026-12-11 09:30:00', $hourlyReport->getEndTime()?->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-11 10:25:00', $twentyPastReport->getEndTime()?->format('Y-m-d H:i:s'));
    }

    /**
     * The jobs that waited are decided by their own schedule and reports, and keep their place among the others: the
     * hourly run ended at 09:30 during the wait, before the 10:00 slot; the quarter-past run is still open after the
     * wait, and the run before it ended at 09:10, before the 09:15 slot. The last job is due at noon only.
     */
    public function testJobsThatWaitedAreDecidedByThemselvesInTheirPlace(): void
    {
        $hourly = $this->createJob('0 * * * *', true);
        $hourlyReport = $this->createReport($hourly, '2026-12-11 09:00:00', null);
        $due = $this->createJob('30 10 * * *', false);
        $quarterPast = $this->createJob('15 * * * *', true);
        $this->createReport($quarterPast, '2026-12-11 09:05:00', '2026-12-11 09:10:00');
        $this->createReport($quarterPast, '2026-12-11 09:15:00', null);
        $this->createJob('0 12 * * *', false);
        $this->entityManager->flush();
        $connection = $this->entityManager->getConnection();
        Clock::set(new SleepCallbackClock(
            new MockClock('2026-12-11 10:30:00 UTC'),
            static function () use ($connection, $hourlyReport): void {
                $connection->update('mh1_cron_job_report', ['end_time' => '2026-12-11 09:30:00', 'exit_code' => 0], ['id' => $hourlyReport->getId()]);
            },
        ));

        self::assertSame(
            [$hourly->getId()->toString(), $due->getId()->toString(), $quarterPast->getId()->toString()],
            $this->ids($this->service()->getScheduledJobs()),
        );
    }

    public function testServiceWaitsLongerThanTheConfiguredCheckIntervalForTheEndTime(): void
    {
        $clock = self::mockTime('2026-12-11 23:11:00 UTC');
        $job = $this->createJob('10 23 * * *', true);
        $this->createReport($job, '2026-12-10 23:10:00', '2026-12-10 23:13:00');
        $this->createReport($job, '2026-12-11 23:10:00', null);
        $this->store();
        $checkInterval = self::getContainer()->getParameter('cronjob.check_interval');
        self::assertIsInt($checkInterval);

        $this->service()->getScheduledJobs();

        $waitedMicroseconds = (int) $clock->now()->format('Uu') - (int) new DateTimeImmutable('2026-12-11 23:11:00 UTC')->format('Uu');
        self::assertGreaterThan($checkInterval * 1000, $waitedMicroseconds);
    }

    public function testStalledJobWithAFinishedLastRunIsDecidedWithoutWaiting(): void
    {
        $clock = self::mockTime('2026-12-11 23:11:00 UTC');
        $job = $this->createJob('10 23 * * *', true);
        $this->createReport($job, '2026-12-10 23:10:00', '2026-12-10 23:13:00');
        $this->store();

        $this->service()->getScheduledJobs();

        self::assertSame('2026-12-11 23:11:00.000000', $clock->now()->format('Y-m-d H:i:s.u'));
    }

    /**
     * The run took 80 minutes. From its start, the 10:00 slot was missed; from its end, the next slot is 11:00.
     */
    public function testLongRunIsJudgedByItsEndTime(): void
    {
        self::mockTime('2026-12-11 10:30:00 UTC');
        $job = $this->createJob('0 * * * *', true);
        $this->createReport($job, '2026-12-11 09:00:00', '2026-12-11 10:20:00');
        $this->store();

        self::assertSame([], $this->ids($this->service()->getScheduledJobs()));
    }

    /**
     * Two runs overlap, as runs of a command that takes no lock can. The one that started last ended at 10:05, so the
     * 10:15 slot was missed; the one that ended last, at 10:20, would have the next slot at 11:15.
     */
    public function testRunThatStartedLastDecidesWhenRunsOverlap(): void
    {
        self::mockTime('2026-12-11 10:30:00 UTC');
        $job = $this->createJob('15 * * * *', true);
        $this->createReport($job, '2026-12-11 09:00:00', '2026-12-11 10:20:00');
        $this->createReport($job, '2026-12-11 10:00:00', '2026-12-11 10:05:00');
        $this->store();

        self::assertSame([$job->getId()->toString()], $this->ids($this->service()->getScheduledJobs()));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideStalledTimeZones(): iterable
    {
        yield 'the schedule in UTC' => ['UTC', false];
        yield 'the schedule in Berlin' => ['Europe/Berlin', true];
    }

    /**
     * The last run ended at 01:30 UTC. Read in UTC, the next slot is 01:00 UTC, half an hour after now; read in
     * Berlin, it is 01:00 in Berlin, 00:00 UTC in winter, half an hour before now.
     */
    #[DataProvider('provideStalledTimeZones')]
    public function testStalledScheduleIsReadInTheExecutionTimeZone(string $executionTimeZone, bool $expectedStarted): void
    {
        $job = $this->createJob('0 1 * * *', true);
        $this->createReport($job, '2026-12-10 01:00:00', '2026-12-10 01:30:00');
        $this->store();

        $lockFactory = new LockFactory(new InMemoryStore());
        $service = new DoctrineCronJobService(
            self::createStub(CronJobLogServiceInterface::class),
            $this->entityManager,
            new MockClock('2026-12-11 00:30:00 UTC'),
            new CronCommandHelperService($lockFactory),
            $lockFactory,
            '',
            1000,
            $executionTimeZone,
        );

        self::assertCount($expectedStarted ? 1 : 0, $service->getScheduledJobs());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideLockPrefixes(): iterable
    {
        yield 'the lock of this deployment' => ['second_', false];
        yield 'the lock of another deployment' => ['first_', true];
    }

    #[DataProvider('provideLockPrefixes')]
    public function testRunWithoutEndTimeIsRecognisedByTheLockOfThisDeployment(string $lockPrefix, bool $expectedStarted): void
    {
        $job = $this->createJob('10 23 * * *', true);
        $this->createReport($job, '2026-12-10 23:10:00', '2026-12-10 23:13:00');
        $this->createReport($job, '2026-12-11 23:10:00', null);
        $this->store();
        $lockFactory = new LockFactory(new InMemoryStore());
        $runningCommand = new CronCommandHelperService($lockFactory, $lockPrefix);
        self::assertTrue($runningCommand->lockCommand('test:sleep'));

        $service = new DoctrineCronJobService(
            self::createStub(CronJobLogServiceInterface::class),
            $this->entityManager,
            new MockClock('2026-12-11 23:11:00 UTC'),
            new CronCommandHelperService($lockFactory, 'second_'),
            $lockFactory,
            '',
            1000,
            'UTC',
        );

        self::assertCount($expectedStarted ? 1 : 0, $service->getScheduledJobs());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideLockStoreFailures(): iterable
    {
        yield 'the store fails to take the lock' => ['save'];
        yield 'the store fails to release the lock' => ['delete'];
    }

    #[DataProvider('provideLockStoreFailures')]
    public function testStalledJobWaitsWhileTheLockStoreFails(string $failingOperation): void
    {
        $stalled = $this->createJob('10 23 * * *', true);
        $this->createReport($stalled, '2026-12-10 23:10:00', '2026-12-10 23:13:00');
        $this->createReport($stalled, '2026-12-11 23:10:00', null);
        $due = $this->createJob('11 23 * * *', false);
        $this->store();
        $lockFactory = new LockFactory($this->failingStore($failingOperation));
        $logger = new BufferingLogger();
        $clock = new MockClock('2026-12-11 23:11:00 UTC');

        $service = new DoctrineCronJobService(
            self::createStub(CronJobLogServiceInterface::class),
            $this->entityManager,
            $clock,
            new CronCommandHelperService($lockFactory, 'second_'),
            $lockFactory,
            '',
            1000,
            'UTC',
            logger: $logger,
        );

        self::assertSame([$due->getId()->toString()], $this->ids($service->getScheduledJobs()));
        self::assertSame('2026-12-11 23:11:00.000000', $clock->now()->format('Y-m-d H:i:s.u'), 'the service waited');
        $logs = $logger->cleanLogs();
        self::assertCount(1, $logs);
        self::assertIsArray($logs[0]);
        [$level, , $context] = $logs[0];
        self::assertSame(LogLevel::ERROR, $level);
        self::assertIsArray($context);
        self::assertSame($stalled->getId()->toString(), $context['job'] ?? null);
        self::assertSame('test:sleep', $context['command'] ?? null);
        self::assertSame('second_test:sleep', $context['lock'] ?? null);
        self::assertInstanceOf(LockException::class, $context['exception'] ?? null);
    }

    public function testStalledJobWhoseKilledRunCameAfterItsLastSlotIsNotStarted(): void
    {
        self::mockTime('2026-12-11 23:25:00 UTC');
        $job = $this->createJob('10 23 * * *', true);
        $this->createReport($job, '2026-12-11 23:10:00', '2026-12-11 23:13:00');
        $this->createReport($job, '2026-12-11 23:20:00', null);
        $this->store();

        self::assertSame([], $this->ids($this->service()->getScheduledJobs()));
    }

    public function testStalledJobWhoseOnlyRunWasKilledIsNotStarted(): void
    {
        self::mockTime('2026-12-11 23:11:00 UTC');
        $job = $this->createJob('10 23 * * *', true);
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

    /**
     * Takes the lock the command takes while it runs, until the kernel shuts down.
     */
    private function lockAsTheRunningCommand(string $command): void
    {
        $helperService = self::getContainer()->get(CronCommandHelperServiceInterface::class);
        self::assertInstanceOf(CronCommandHelperServiceInterface::class, $helperService);
        self::assertTrue($helperService->lockCommand($command));
    }

    /**
     * A lock store that fails from the given operation on, like a store whose directory is not writable or whose
     * server is down.
     */
    private function failingStore(string $failingOperation): PersistingStoreInterface
    {
        return new class($failingOperation) implements PersistingStoreInterface {
            private bool $down = false;

            public function __construct(private readonly string $failingOperation)
            {
            }

            #[\Override]
            public function save(Key $key): void
            {
                $this->failOn('save');
            }

            #[\Override]
            public function delete(Key $key): void
            {
                $this->failOn('delete');
            }

            #[\Override]
            public function exists(Key $key): bool
            {
                $this->failOn('exists');

                return false;
            }

            #[\Override]
            public function putOffExpiration(Key $key, float $ttl): void
            {
            }

            private function failOn(string $operation): void
            {
                $this->down = $this->down || $operation === $this->failingOperation;
                if ($this->down) {
                    throw new RuntimeException('The lock store is not available.');
                }
            }
        };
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
