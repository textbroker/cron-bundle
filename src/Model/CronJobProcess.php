<?php

declare(strict_types=1);

namespace MH1\CronBundle\Model;

use Symfony\Component\Process\Process;

final readonly class CronJobProcess
{
    public function __construct(
        private Process $process,
        private CronJobReportInterface $report,
    ) {
    }

    public function getProcess(): Process
    {
        return $this->process;
    }

    public function getReport(): CronJobReportInterface
    {
        return $this->report;
    }
}
