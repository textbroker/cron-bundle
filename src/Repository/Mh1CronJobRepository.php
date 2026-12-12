<?php

declare(strict_types=1);

namespace MH1\CronBundle\Repository;

use Doctrine\ORM\EntityRepository;
use MH1\CronBundle\Entity\Mh1CronJob;

/**
 * @extends EntityRepository<Mh1CronJob>
 */
final class Mh1CronJobRepository extends EntityRepository
{
    /**
     * @return list<Mh1CronJob>
     */
    public function findEnabledJobs(): array
    {
        return $this->findBy(['enabled' => true]);
    }
}
