<?php

declare(strict_types=1);

namespace MH1\CronBundle\Service;

use MH1\CronBundle\Model\CronJobInterface;
use MH1\CronBundle\Model\CronJobReportInterface;

interface CronJobLogServiceInterface
{
    public function logStart(CronJobInterface $cronJob): CronJobReportInterface;

    public function logEnd(
        CronJobReportInterface $runReport,
        ?int $exitCode,
        string $output,
    ): CronJobReportInterface;
}
