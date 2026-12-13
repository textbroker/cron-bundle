<?php

declare(strict_types=1);

namespace MH1\CronBundle\Tests\Unit\Entity;

use DateTime;
use InvalidArgumentException;
use MH1\CronBundle\Entity\Mh1CronJob;
use MH1\CronBundle\Entity\Mh1CronJobReport;
use MH1\CronBundle\Model\CronJobInterface;
use PHPUnit\Framework\TestCase;

final class Mh1CronJobReportTest extends TestCase
{
    public function testReportIsAddedToTheReportsOfItsJob(): void
    {
        $job = new Mh1CronJob();

        $report = new Mh1CronJobReport($job, new DateTime());

        self::assertSame($job, $report->getCronJob());
        self::assertSame([$report], $job->getReports()->toArray());
    }

    public function testReportBelongsToAnMh1CronJob(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/^A report belongs to an MH1\\\\CronBundle\\\\Entity\\\\Mh1CronJob, .+ given\.$/');

        new Mh1CronJobReport(self::createStub(CronJobInterface::class), new DateTime());
    }
}
