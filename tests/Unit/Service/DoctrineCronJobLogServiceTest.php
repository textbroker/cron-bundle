<?php

declare(strict_types=1);

namespace MH1\CronBundle\Tests\Unit\Service;

use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use MH1\CronBundle\Entity\Mh1CronJob;
use MH1\CronBundle\Entity\Mh1CronJobReport;
use MH1\CronBundle\Service\DoctrineCronJobLogService;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Clock\MockClock;

final class DoctrineCronJobLogServiceTest extends TestCase
{
    public function testLogging(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::exactly(2))
            ->method('persist')
            ->willReturnCallback(static function (object $entity): void {
                self::assertInstanceOf(Mh1CronJobReport::class, $entity);
                $entity->setId(99);
            });
        $entityManager->expects(self::exactly(2))->method('flush');
        $clock = new MockClock('2026-12-11 23:10:00.750', 'Europe/Berlin');
        $service = new DoctrineCronJobLogService($entityManager, $clock);

        $uuid = Uuid::uuid4();
        $cronJob = new Mh1CronJob()->setId($uuid)->setTitle('test123')->setCommand('test:command');

        $startReport = $service->logStart($cronJob);

        self::assertInstanceOf(Mh1CronJobReport::class, $startReport);
        self::assertSame(99, $startReport->getId());
        self::assertSame($cronJob, $startReport->getCronJob());
        self::assertSame([$startReport], $cronJob->getReports()->toArray());
        self::assertInstanceOf(DateTime::class, $startReport->getStartTime());
        self::assertSame('2026-12-11 22:10:00 UTC', $startReport->getStartTime()->format('Y-m-d H:i:s e'));
        self::assertNull($startReport->getEndTime());
        self::assertNull($startReport->getExitCode());
        self::assertNull($startReport->getOutput());
        self::assertNull($startReport->getDuration());

        $clock->sleep(5);
        $endReport = $service->logEnd($startReport, 1, "checked\nrun success");

        self::assertSame($startReport, $endReport);
        self::assertSame('2026-12-11 22:10:00 UTC', $endReport->getStartTime()->format('Y-m-d H:i:s e'));
        self::assertInstanceOf(DateTime::class, $endReport->getEndTime());
        self::assertSame('2026-12-11 22:10:05 UTC', $endReport->getEndTime()->format('Y-m-d H:i:s e'));
        self::assertSame(5, $endReport->getDuration());
        self::assertSame(1, $endReport->getExitCode());
        self::assertSame("checked\nrun success", $endReport->getOutput());
    }
}
