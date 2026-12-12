<?php

declare(strict_types=1);

namespace MH1\CronBundle\Repository;

use Doctrine\ORM\EntityRepository;
use MH1\CronBundle\Entity\Mh1CronJob;
use MH1\CronBundle\Entity\Mh1CronJobReport;

/**
 * @extends EntityRepository<Mh1CronJobReport>
 */
final class Mh1CronJobReportRepository extends EntityRepository
{
    /**
     * The run that started last, also while it still runs and has no end time.
     */
    public function findLastExecutionByJob(Mh1CronJob $cronJob): ?Mh1CronJobReport
    {
        return $this->findOneBy(['cronJob' => $cronJob], ['startTime' => 'DESC']);
    }
}
