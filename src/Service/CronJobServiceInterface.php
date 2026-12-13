<?php

declare(strict_types=1);

namespace MH1\CronBundle\Service;

use MH1\CronBundle\Model\CronJobInterface;

interface CronJobServiceInterface
{
    /**
     * Returns when every started job has finished.
     *
     * @param iterable<CronJobInterface>|null $cronJobs null for the scheduled ones
     */
    public function execute(?iterable $cronJobs = null): void;
}
