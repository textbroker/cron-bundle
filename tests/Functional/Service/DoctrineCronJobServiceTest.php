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
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LogLevel;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\ErrorHandler\BufferingLogger;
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
        // 10:30 in Los Angeles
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
        self::mockTime('2026-12-11 23:11:00 UTC');
        $job = $this->createJob('10 23 * * *', true);
        $this->createReport($job, '2026-12-10 23:10:00', '2026-12-10 23:13:00');
        $this->createReport($job, '2026-12-11 23:10:00', null);
        $this->store();
        $this->lockAsTheRunningCommand('test:sleep');

        self::assertSame([], $this->ids($this->service()->getScheduledJobs()));
    }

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
        $lockFactory->setLogger($logger);

        $service = new DoctrineCronJobService(
            self::createStub(CronJobLogServiceInterface::class),
            $this->entityManager,
            new MockClock('2026-12-11 23:11:00 UTC'),
            new CronCommandHelperService($lockFactory),
            $lockFactory,
            '',
            1000,
            'UTC',
        );

        self::assertSame([$due->getId()->toString()], $this->ids($service->getScheduledJobs()));
        self::assertContains(LogLevel::NOTICE, array_column($logger->cleanLogs(), 0));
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
     * A lock store that fails from the given operation on, the way a store fails whose directory is not writable or
     * whose server goes down.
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
