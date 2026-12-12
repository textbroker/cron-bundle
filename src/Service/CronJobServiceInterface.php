<?php

declare(strict_types=1);

namespace MH1\CronBundle\Service;

use MH1\CronBundle\Model\CronJobInterface;

interface CronJobServiceInterface
{
    /**
     * Runs the given jobs, by default the scheduled ones, and returns when all of them have finished.
     *
     * @param iterable<CronJobInterface>|null $cronJobs
     */
    public function execute(?iterable $cronJobs = null): void;
}
