<?php

declare(strict_types=1);

namespace MH1\CronBundle\Tests\Functional\Command;

use MH1\CronBundle\Tests\Functional\DatabaseTestCase;
use MH1\CronBundle\Tests\Functional\SleepCommand;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The runner starts the jobs through bin/console of the test kernel. They run the sleep command, which waits for the
 * release file.
 */
final class CronRunCommandTest extends DatabaseTestCase
{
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

    private function countStarts(): int
    {
        $startedFile = SleepCommand::startedFile($this->cacheDir);
        clearstatcache(true, $startedFile);

        return file_exists($startedFile) ? \count(file($startedFile) ?: []) : 0;
    }
}
