<?php

declare(strict_types=1);

namespace MH1\CronBundle\Model;

interface CronJobInterface
{
    public function getTitle(): string;

    public function getDescription(): ?string;

    /**
     * A command name only, e.g. "app:fetch:data": the runner passes it as one argument, so options and arguments do
     * not work.
     */
    public function getCommand(): string;

    public function isEnabled(): bool;

    /**
     * Crontab syntax, e.g. "5 * * * *".
     */
    public function getSchedule(): string;
}
