<?php

declare(strict_types=1);

namespace MH1\CronBundle\Tests\Functional\Command;

use MH1\CronBundle\Service\CronCommandHelperServiceInterface;
use MH1\CronBundle\Tests\Functional\DatabaseTestCase;
use MH1\CronBundle\Tests\Functional\SleepCommand;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

/**
 * The runner starts the jobs through bin/console of the test kernel. They run the sleep command, which waits for the
 * release file.
 */
final class CronRunCommandTest extends DatabaseTestCase
{
    private const int SIGKILL = 9;

    private string $cacheDir;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->cacheDir = self::$kernel?->getCacheDir() ?? '';
        foreach ([SleepCommand::startedFile($this->cacheDir), SleepCommand::releaseFile($this->cacheDir)] as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }
    }

    public function testDueJobRunsAndIsReported(): void
    {
        $job = $this->createJob('* * * * *', false);
        $this->store();
        touch(SleepCommand::releaseFile($this->cacheDir));

        $tester = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('mh1:cron:run'));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame(1, $this->countStarts());
        $reports = $this->findReports($job->getId());
        self::assertCount(1, $reports);
        self::assertSame(0, $reports[0]->getExitCode());
        self::assertNotNull($reports[0]->getEndTime());
        self::assertStringContainsString('released', (string) $reports[0]->getOutput());
    }

    public function testFailingJobIsReportedWithItsExitCode(): void
    {
        $job = $this->createJob('* * * * *', false)->setCommand('test:missing');
        $this->store();

        $tester = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('mh1:cron:run'));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        $reports = $this->findReports($job->getId());
        self::assertCount(1, $reports);
        self::assertSame(Command::FAILURE, $reports[0]->getExitCode());
        self::assertNotNull($reports[0]->getEndTime());
        self::assertStringContainsString('Command "test:missing" is not defined.', (string) $reports[0]->getOutput());
    }

    /**
     * The job missed its slot half an hour ago, so the first runner starts it. The second runner comes while that run
     * still goes on, and must not start the job a second time.
     */
    public function testStalledJobIsNotStartedAgainWhileItRuns(): void
    {
        $job = $this->createJob($this->scheduleHalfAnHourAway(), true);
        $this->createReport($job, '2025-06-01 10:00:00', '2025-06-01 10:03:00');
        $this->store();

        $firstRunner = $this->runner();
        $firstRunner->start();
        self::assertTrue($this->waitUntil(fn (): bool => $this->countStarts() === 1), 'the first runner did not start the job');

        $secondRunner = $this->runner();
        $secondRunner->start();
        $this->waitUntil(fn (): bool => !$secondRunner->isRunning() || $this->countStarts() > 1);
        $secondRunnerFinishedFirst = !$secondRunner->isRunning();

        touch(SleepCommand::releaseFile($this->cacheDir));
        $firstRunner->wait();
        $secondRunner->wait();

        self::assertSame(1, $this->countStarts(), 'starts of the job');
        self::assertTrue($secondRunnerFinishedFirst, 'the second runner waited for a job');
        self::assertSame(0, $secondRunner->getExitCode());
        self::assertSame(0, $firstRunner->getExitCode());
        $reports = $this->findReports($job->getId());
        self::assertCount(2, $reports);
        self::assertSame('2025-06-01 10:03:00', $reports[0]->getEndTime()?->format('Y-m-d H:i:s'));
        self::assertSame(0, $reports[1]->getExitCode());
        self::assertStringContainsString('released', (string) $reports[1]->getOutput());

        // the run has finished, and the next slot is half an hour away
        $this->runner()->mustRun();
        self::assertSame(1, $this->countStarts());
        self::assertCount(2, $this->findReports($job->getId()));
    }

    /**
     * The runner and then the job process are killed, so the run's report never gets an end time. While the job
     * process still holds its lock, the next runner leaves the job alone; once it is gone, the next runner catches up
     * the missed slot again.
     */
    public function testStalledJobWhoseRunWasKilledStartsAgain(): void
    {
        $job = $this->createJob($this->scheduleHalfAnHourAway(), true);
        $this->createReport($job, '2025-06-01 10:00:00', '2025-06-01 10:03:00');
        $this->store();

        $firstRunner = $this->runner();
        $firstRunner->start();
        self::assertTrue($this->waitUntil(fn (): bool => $this->countStarts() === 1), 'the first runner did not start the job');
        $firstRunner->signal(self::SIGKILL);
        $firstRunner->wait();

        $secondRunner = $this->runner();
        $secondRunner->start();
        $this->waitUntil(fn (): bool => !$secondRunner->isRunning() || $this->countStarts() > 1);
        self::assertSame(1, $this->countStarts(), 'starts of the job while the killed runner\'s job still runs');

        posix_kill($this->startedPids()[0], self::SIGKILL);
        self::assertTrue($this->waitUntil($this->isLockFree(...)), 'the killed job still holds its lock');

        $thirdRunner = $this->runner();
        $thirdRunner->start();
        $restarted = $this->waitUntil(fn (): bool => $this->countStarts() === 2);
        touch(SleepCommand::releaseFile($this->cacheDir));
        $secondRunner->wait();
        $thirdRunner->wait();

        self::assertTrue($restarted, 'the third runner did not start the job again');
        self::assertSame(2, $this->countStarts());
        self::assertSame(0, $thirdRunner->getExitCode());
        $reports = $this->findReports($job->getId());
        self::assertCount(3, $reports);
        self::assertNull($reports[1]->getEndTime());
        self::assertSame(0, $reports[2]->getExitCode());
        self::assertStringContainsString('released', (string) $reports[2]->getOutput());
    }

    /**
     * A schedule with one slot an hour, half an hour away from now on both sides, so that the job is never due while
     * the test runs. The runner processes read the time of day, which the test cannot mock.
     */
    private function scheduleHalfAnHourAway(): string
    {
        return \sprintf('%d * * * *', ((int) gmdate('i') + 30) % 60);
    }

    /**
     * bin/console mh1:cron:run as a process of its own, as a crontab starts it.
     */
    private function runner(): Process
    {
        $process = new Process([\PHP_BINARY, __DIR__ . '/../bin/console', 'mh1:cron:run']);
        $process->setTimeout(60);

        return $process;
    }

    private function waitUntil(callable $condition, int $seconds = 20): bool
    {
        $deadline = microtime(true) + $seconds;
        while (!$condition()) {
            if (microtime(true) > $deadline) {
                return false;
            }

            usleep(50_000);
        }

        return true;
    }

    private function countStarts(): int
    {
        return \count($this->startedPids());
    }

    /**
     * @return list<int> the process ids of the started sleep commands
     */
    private function startedPids(): array
    {
        $startedFile = SleepCommand::startedFile($this->cacheDir);
        clearstatcache(true, $startedFile);

        return file_exists($startedFile)
            ? array_map(intval(...), file($startedFile, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: [])
            : [];
    }

    private function isLockFree(): bool
    {
        $helperService = self::getContainer()->get(CronCommandHelperServiceInterface::class);
        self::assertInstanceOf(CronCommandHelperServiceInterface::class, $helperService);
        if (!$helperService->lockCommand('test:sleep')) {
            return false;
        }

        $helperService->releaseCommand();

        return true;
    }
}
