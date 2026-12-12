<?php

declare(strict_types=1);

namespace MH1\CronBundle\Model;

interface CronJobInterface
{
    public function getTitle(): string;

    public function getDescription(): ?string;

    /**
     * The name of the console command, e.g. "app:fetch:data". The runner passes it as a single argument, so it
     * cannot carry options or arguments.
     */
    public function getCommand(): string;

    public function isEnabled(): bool;

    /**
     * The schedule in crontab syntax, e.g. "5 * * * *".
     */
    public function getSchedule(): string;
}
