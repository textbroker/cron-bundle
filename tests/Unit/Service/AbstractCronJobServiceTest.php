<?php

declare(strict_types=1);

namespace MH1\CronBundle\Tests\Unit\Service;

use MH1\CronBundle\Entity\Mh1CronJob;
use MH1\CronBundle\Model\CronJobInterface;
use MH1\CronBundle\Model\CronJobReportInterface;
use MH1\CronBundle\Service\AbstractCronJobService;
use MH1\CronBundle\Service\CronJobLogServiceInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Process\Process;

final class AbstractCronJobServiceTest extends TestCase
{
    /**
     * The process of the first job cannot start, the one of the second exits with 3. The runner reports the end of both.
     */
    public function testFailingJobsAreReportedWithTheirExitCode(): void
    {
        $reports = [
            'app:not-starting' => self::createStub(CronJobReportInterface::class),
            'app:failing' => self::createStub(CronJobReportInterface::class),
        ];
        $ends = [];
        $logService = $this->createMock(CronJobLogServiceInterface::class);
        $logService->expects(self::exactly(2))
            ->method('logStart')
            ->willReturnCallback(static fn (CronJobInterface $job): CronJobReportInterface => $reports[$job->getCommand()]);
        $logService->expects(self::exactly(2))
            ->method('logEnd')
            ->willReturnCallback(static function (CronJobReportInterface $report, ?int $exitCode, string $output) use (&$ends): CronJobReportInterface {
                $ends[] = [$report, $exitCode, $output];

                return $report;
            });

        $service = new class($logService, new MockClock(), '', 2) extends AbstractCronJobService {
            #[\Override]
            public function getEnabledJobs(): array
            {
                return [];
            }

            #[\Override]
            public function createProcess(CronJobInterface $cronJob): Process
            {
                return $cronJob->getCommand() === 'app:not-starting'
                    ? new Process([\PHP_BINARY, '-v'], '/nonexistent')
                    : new Process([\PHP_BINARY, '-r', 'echo "failed"; exit(3);']);
            }
        };

        $service->execute([
            new Mh1CronJob()->setCommand('app:not-starting'),
            new Mh1CronJob()->setCommand('app:failing'),
        ]);

        self::assertSame(
            [
                [$reports['app:not-starting'], Command::FAILURE, 'The provided cwd "/nonexistent" does not exist.'],
                [$reports['app:failing'], 3, 'failed' . \PHP_EOL . \PHP_EOL],
            ],
            $ends,
        );
    }
}
