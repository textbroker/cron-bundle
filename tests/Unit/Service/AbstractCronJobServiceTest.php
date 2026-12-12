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
use Symfony\Component\Process\Exception\RuntimeException;
use Symfony\Component\Process\Process;

final class AbstractCronJobServiceTest extends TestCase
{
    /**
     * The process of the first job cannot start, the one of the second has exited with 3. The runner reports the end
     * of both.
     */
    public function testFailingJobsAreReportedWithTheirExitCode(): void
    {
        $notStarting = self::createStub(Process::class);
        $notStarting->method('start')->willThrowException(new RuntimeException('The process cannot start.'));
        $failing = self::createStub(Process::class);
        $failing->method('isRunning')->willReturn(false);
        $failing->method('getExitCode')->willReturn(3);
        $failing->method('getOutput')->willReturn('failed');
        $failing->method('getErrorOutput')->willReturn('error');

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

        $service = new class(['app:not-starting' => $notStarting, 'app:failing' => $failing], $logService) extends AbstractCronJobService {
            /**
             * @param array<string, Process> $processes
             */
            public function __construct(private readonly array $processes, CronJobLogServiceInterface $cronJobLogService)
            {
                parent::__construct($cronJobLogService, new MockClock(), '', 1000);
            }

            #[\Override]
            public function getEnabledJobs(): array
            {
                return [];
            }

            #[\Override]
            public function createProcess(CronJobInterface $cronJob): Process
            {
                return $this->processes[$cronJob->getCommand()];
            }
        };

        $service->execute([
            new Mh1CronJob()->setCommand('app:not-starting'),
            new Mh1CronJob()->setCommand('app:failing'),
        ]);

        self::assertSame(
            [
                [$reports['app:not-starting'], Command::FAILURE, 'The process cannot start.'],
                [$reports['app:failing'], 3, 'failed' . \PHP_EOL . \PHP_EOL . 'error'],
            ],
            $ends,
        );
    }
}
