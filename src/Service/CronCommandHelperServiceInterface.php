<?php

declare(strict_types=1);

namespace MH1\CronBundle\Service;

use Symfony\Component\Console\Output\OutputInterface;

interface CronCommandHelperServiceInterface
{
    public function trackCommandIsLocked(OutputInterface $output, string $name): int;

    public function lockCommand(string $name): bool;

    public function releaseCommand(): void;

    public function getLockName(string $name): string;
}
