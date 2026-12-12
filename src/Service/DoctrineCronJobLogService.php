<?php

declare(strict_types=1);

namespace MH1\CronBundle\Service;

use DateTime;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use MH1\CronBundle\Entity\Mh1CronJobReport;
use MH1\CronBundle\Model\CronJobInterface;
use MH1\CronBundle\Model\CronJobReportInterface;
use Psr\Clock\ClockInterface;

final readonly class DoctrineCronJobLogService implements CronJobLogServiceInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    #[\Override]
    public function logStart(CronJobInterface $cronJob): CronJobReportInterface
    {
        $runReport = new Mh1CronJobReport($cronJob, $this->now());

        $this->entityManager->persist($runReport);
        $this->entityManager->flush();

        return $runReport;
    }

    #[\Override]
    public function logEnd(
        CronJobReportInterface $runReport,
        ?int $exitCode,
        string $output,
    ): CronJobReportInterface {
        $endTime = $this->now();
        $runReport->setEndTime($endTime);
        $runReport->setExitCode($exitCode);
        $runReport->setOutput($output);
        $runReport->setDuration($endTime->getTimestamp() - $runReport->getStartTime()->getTimestamp());

        $this->entityManager->persist($runReport);
        $this->entityManager->flush();

        return $runReport;
    }

    /**
     * The reports hold DateTime objects in UTC.
     */
    private function now(): DateTime
    {
        return DateTime::createFromImmutable($this->clock->now())->setTimezone(new DateTimeZone('UTC'));
    }
}
