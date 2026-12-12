<?php

declare(strict_types=1);

namespace MH1\CronBundle\Tests\Functional;

use DateTime;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use MH1\CronBundle\Entity\Mh1CronJob;
use MH1\CronBundle\Entity\Mh1CronJobReport;
use Ramsey\Uuid\UuidInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Boots the test kernel on a new database file.
 */
abstract class DatabaseTestCase extends KernelTestCase
{
    protected EntityManagerInterface $entityManager;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;

        // the connection opens on the first query, so the file can be replaced up to here
        $databaseFile = $entityManager->getConnection()->getParams()['path'] ?? '';
        if (file_exists($databaseFile)) {
            unlink($databaseFile);
        }

        new SchemaTool($entityManager)->createSchema($entityManager->getMetadataFactory()->getAllMetadata());
    }

    protected function createJob(string $schedule, bool $executeStalled, bool $enabled = true): Mh1CronJob
    {
        $job = new Mh1CronJob()
            ->setTitle($schedule)
            ->setCommand('test:sleep')
            ->setSchedule($schedule)
            ->setEnabled($enabled)
            ->setExecuteStalled($executeStalled);
        $this->entityManager->persist($job);

        return $job;
    }

    /**
     * @param string      $startTime UTC
     * @param string|null $endTime   UTC, null for a run that has not finished
     */
    protected function createReport(Mh1CronJob $job, string $startTime, ?string $endTime): Mh1CronJobReport
    {
        $utc = new DateTimeZone('UTC');
        $report = new Mh1CronJobReport($job, new DateTime($startTime, $utc));
        if ($endTime !== null) {
            $report->setEndTime(new DateTime($endTime, $utc));
            $report->setExitCode(0);
        }

        $this->entityManager->persist($report);

        return $report;
    }

    /**
     * Writes the pending changes and empties the identity map, so that the next read comes from the database.
     */
    protected function store(): void
    {
        $this->entityManager->flush();
        $this->entityManager->clear();
    }

    protected function reloadJob(UuidInterface $id): Mh1CronJob
    {
        $job = $this->entityManager->find(Mh1CronJob::class, $id);
        self::assertNotNull($job);

        return $job;
    }

    /**
     * @return list<Mh1CronJobReport>
     */
    protected function findReports(UuidInterface $jobId): array
    {
        $this->entityManager->clear();

        return $this->entityManager->getRepository(Mh1CronJobReport::class)->findBy(['cronJob' => $jobId], ['id' => 'ASC']);
    }
}
