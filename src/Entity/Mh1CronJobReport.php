<?php

declare(strict_types=1);

namespace MH1\CronBundle\Entity;

use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use MH1\CronBundle\Doctrine\UtcDateTimeType;
use MH1\CronBundle\Model\CronJobInterface;
use MH1\CronBundle\Model\CronJobReportInterface;
use MH1\CronBundle\Repository\Mh1CronJobReportRepository;

#[ORM\Entity(repositoryClass: Mh1CronJobReportRepository::class)]
class Mh1CronJobReport implements CronJobReportInterface
{
    #[ORM\Column(type: Types::INTEGER)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    private int $id;

    #[ORM\ManyToOne(targetEntity: Mh1CronJob::class, cascade: ['persist', 'remove'], inversedBy: 'cronJobReports')]
    #[ORM\JoinColumn(nullable: false)]
    private Mh1CronJob $cronJob;

    #[ORM\Column(type: UtcDateTimeType::NAME, nullable: true)]
    private ?DateTimeInterface $endTime = null;

    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    private ?int $exitCode = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $output = null;

    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    private ?int $duration = null;

    /**
     * @throws InvalidArgumentException if the job is not an Mh1CronJob
     */
    public function __construct(
        CronJobInterface $cronJob,
        #[ORM\Column(type: UtcDateTimeType::NAME)]
        private DateTimeInterface $startTime,
    ) {
        $this->setCronJob($cronJob);
        $this->cronJob->getReports()->add($this);
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function setId(int $id): self
    {
        $this->id = $id;

        return $this;
    }

    #[\Override]
    public function getCronJob(): CronJobInterface
    {
        return $this->cronJob;
    }

    /**
     * @throws InvalidArgumentException if the job is not an Mh1CronJob
     */
    public function setCronJob(CronJobInterface $cronJob): CronJobReportInterface
    {
        if (!$cronJob instanceof Mh1CronJob) {
            throw new InvalidArgumentException(\sprintf('A report belongs to an %s, %s given.', Mh1CronJob::class, $cronJob::class));
        }

        $this->cronJob = $cronJob;

        return $this;
    }

    #[\Override]
    public function getStartTime(): DateTimeInterface
    {
        return $this->startTime;
    }

    public function setStartTime(DateTimeInterface $startTime): CronJobReportInterface
    {
        $this->startTime = $startTime;

        return $this;
    }

    #[\Override]
    public function getEndTime(): ?DateTimeInterface
    {
        return $this->endTime;
    }

    #[\Override]
    public function setEndTime(?DateTimeInterface $endTime): CronJobReportInterface
    {
        $this->endTime = $endTime;

        return $this;
    }

    #[\Override]
    public function getExitCode(): ?int
    {
        return $this->exitCode;
    }

    #[\Override]
    public function setExitCode(?int $exitCode): CronJobReportInterface
    {
        $this->exitCode = $exitCode;

        return $this;
    }

    #[\Override]
    public function getOutput(): ?string
    {
        return $this->output;
    }

    #[\Override]
    public function setOutput(?string $output): CronJobReportInterface
    {
        $this->output = $output;

        return $this;
    }

    #[\Override]
    public function getDuration(): ?int
    {
        return $this->duration;
    }

    #[\Override]
    public function setDuration(?int $duration): CronJobReportInterface
    {
        $this->duration = $duration;

        return $this;
    }
}
