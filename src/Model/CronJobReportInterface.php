<?php

declare(strict_types=1);

namespace MH1\CronBundle\Model;

use DateTimeInterface;

interface CronJobReportInterface
{
    public function __construct(CronJobInterface $cronJob, DateTimeInterface $startTime);

    public function getCronJob(): CronJobInterface;

    public function getStartTime(): DateTimeInterface;

    public function setEndTime(?DateTimeInterface $endTime): self;

    public function getEndTime(): ?DateTimeInterface;

    public function setExitCode(?int $exitCode): self;

    public function getExitCode(): ?int;

    public function setOutput(?string $output): self;

    public function getOutput(): ?string;

    public function setDuration(?int $duration): self;

    public function getDuration(): ?int;
}
