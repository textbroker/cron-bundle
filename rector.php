<?php

declare(strict_types=1);

use MH1\CronBundle\Command\AbstractCronCommand;
use MH1\CronBundle\Entity\Mh1CronJob;
use MH1\CronBundle\Entity\Mh1CronJobReport;
use MH1\CronBundle\Model\CronJobInterface;
use MH1\CronBundle\Model\CronJobReportInterface;
use MH1\CronBundle\Service\AbstractCronJobService;
use MH1\CronBundle\Service\CronCommandHelperServiceInterface;
use MH1\CronBundle\Service\CronJobLogServiceInterface;
use MH1\CronBundle\Service\CronJobServiceInterface;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    ->withPhpSets()
    ->withPreparedSets(deadCode: true, codeQuality: true, typeDeclarations: true)
    ->withAttributesSets(true, true, sensiolabs: true)
    // Applications extend, implement or call these, so Rector must not change their parameter or return types.
    ->withTypeGuardedClasses([
        AbstractCronCommand::class,
        CronCommandHelperServiceInterface::class,
        CronJobInterface::class,
        CronJobReportInterface::class,
        CronJobLogServiceInterface::class,
        CronJobServiceInterface::class,
        AbstractCronJobService::class,
        Mh1CronJob::class,
        Mh1CronJobReport::class,
    ]);
