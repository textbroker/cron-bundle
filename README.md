# cron-bundle

Simple Symfony bundle to schedule commands. The jobs are rows of a database table, and `bin/console mh1:cron:run`,
started every minute by cron, runs the ones that are due.
Uses [symfony/lock](https://symfony.com/doc/current/components/lock.html) to make sure a specific command can't run more than once at the same time.
Different commands are executed in parallel.

This is Textbroker's fork of [m-h-1/cron-bundle](https://github.com/m-h-1/cron-bundle) and keeps its package name.

## TOC

* [Requirements](#requirements)
* [Usage](#usage)
  * [Register new job](#register-new-job)
  * [Execute jobs](#execute-jobs)
  * [Stalled job executions](#stalled-job-executions)
* [Installation](#installation)
  * [Step 1: Download the bundle](#step-1-download-the-bundle)
  * [Step 2: Enable the bundle](#step-2-enable-the-bundle)
  * [Step 3: Create DB tables](#step-3-create-db-tables)
  * [Step 4: Add to crontab](#step-4-add-to-crontab)
* [Config](#config)
* [Upgrading from 2.x](#upgrading-from-2x)
* [Development](#development)

## Requirements

- PHP 8.5 or later
- Symfony 7.4 with FrameworkBundle
- Doctrine ORM 3.8+, DBAL 4.6+ and DoctrineBundle 3.4+

## Usage

### Register new job

Simply register a new job by creating a new entry in `mh1_cron_job`.

```sql
INSERT INTO mh1_cron_job (id, title, description, command, enabled, schedule, execute_stalled)
VALUES ('d63a6a70-0b56-4b0d-bdfb-06e4c7e7a2eb', 'Symfony Help Command', 'display the Symfony help', 'help', 1, '*/15 * * * *', 1);
```
|FieldName|Description|
|---------|-----------|
|`id`|uuidv4|
|`title`|Title of the command|
|`description`|Optional description|
|`command`|Name of the Symfony command, without options or arguments: the runner passes the whole value as one argument|
|`enabled`|TRUE/1 if job should be enabled for execution, otherwise FALSE/0|
|`schedule`|Crontab style schedule [help](https://crontab.guru/)|
|`execute_stalled`|[see](#stalled-job-executions)|

A command that extends `MH1\CronBundle\Command\AbstractCronCommand` and implements `executeCronCommand()` holds a
lock while it runs. Another instance started at the same time exits with `AbstractCronCommand::SKIPPED` (19)
instead.

### Execute jobs

```console
$ bin/console mh1:cron:run
```

The runner starts every due job as a process of its own, writes a report row to `mh1_cron_job_report` at the start
and at the end of each, and returns when all of them have finished. The report times are in UTC.

### Stalled job executions

**This only works for jobs that ran at least once in the past!**

The Doctrine integration also provides the possibility to execute stalled jobs. 

A stalled job is a job that was supposed to be executed at a specific time but was not executed due to being temporarily disabled or 
`bin/console mh1:cron:run` was not run, but should be run once the job is enabled again.

For example, you have a job that runs every night at 1 AM, but for some reason (e.g. server maintenance) 
the jobs are not executed between 0:30 AM and 3 AM.
If `executeStalled` (`execute_stalled` DB column) is set to true, the job will be executed after the maintenance window at 3 AM.

The runner looks at the job's last execution, the report that started last:

- No report: the job is not started as a stalled one.
- The report has an end time: the job is started when the schedule had a run between that end time and now.
- The report has no end time: the runner has not recorded the end of that run (yet). While the lock that
  `AbstractCronCommand` takes for the command is held, the run goes on and the job is not started. A free lock means
  the command has ended, but the runner that started it records the end only at its next check of its processes,
  up to `check_interval` later. So the runner waits twice `check_interval`, once for all such jobs, and reads their
  reports again. With an end time by then, the job is judged by it as above. Still without one, the run was killed,
  and the job is started when the schedule had a run between the latest end time of its reports and now.

A command that does not extend `AbstractCronCommand` takes no lock, so a report of it without end time holds the job
back only for that wait.

When the lock store fails, the lock counts as held and the job is not started. A store that throws, such as `flock`
in a directory that is not writable or a store whose server is down, is logged as an error with the job id, the
command, the lock name and the exception, through the `Psr\Log\LoggerInterface` service. The `semaphore` store
reports a semaphore it cannot get as a lock that someone else holds: the job waits as for a run that goes on, and
the lock component logs only that the lock is held.

## Installation

### Step 1: Download the Bundle

The fork is not on Packagist: add its GitHub repository to the repositories in your composer.json, otherwise
Composer installs the upstream package of the same name.

```json
"repositories": [
    {
        "type": "vcs",
        "url": "https://github.com/textbroker/cron-bundle.git"
    }
],
"require": {
    "m-h-1/cron-bundle": "^3.0"
}
```

### Step 2: Enable the Bundle

```php
// config/bundles.php

return [
    // ...
    Symfony\Bundle\FrameworkBundle\FrameworkBundle::class => ['all' => true],
    Doctrine\Bundle\DoctrineBundle\DoctrineBundle::class => ['all' => true],
    MH1\CronBundle\MH1CronBundle::class => ['all' => true],
];
```

The bundle adds its entity mapping and the Doctrine types `uuid` and `mh1_cron_utc_datetime` to the DoctrineBundle
configuration.

### Step 3: Create DB Tables

Create tables for the Doctrine entities:

#### DoctrineMigrations

```console
$ bin/console doctrine:migrations:diff
$ bin/console doctrine:migrations:migrate
```

#### raw SQL

```sql
CREATE TABLE mh1_cron_job
(
    id              CHAR(36)     NOT NULL PRIMARY KEY,
    title           VARCHAR(255) NOT NULL,
    description     VARCHAR(255) NULL,
    command         VARCHAR(255) NOT NULL,
    enabled         TINYINT(1)   NOT NULL,
    schedule        VARCHAR(255) NOT NULL,
    execute_stalled TINYINT(1)   NOT NULL
) COLLATE = utf8mb4_unicode_ci;

CREATE TABLE mh1_cron_job_report
(
    id          INT AUTO_INCREMENT PRIMARY KEY,
    cron_job_id CHAR(36) NOT NULL,
    start_time  DATETIME NOT NULL,
    end_time    DATETIME NULL,
    exit_code   INT      NULL,
    output      LONGTEXT NULL,
    duration    INT      NULL,
    CONSTRAINT fk_a297993479099ed8 FOREIGN KEY (cron_job_id) REFERENCES mh1_cron_job (id)
) COLLATE = utf8mb4_unicode_ci;

CREATE INDEX idx_a297993479099ed8 ON mh1_cron_job_report (cron_job_id);
```

### Step 4: Add to crontab

Add the command to crontab and replace PATH_TO_APPLICATION with the path to your Symfony project directory.

```console
* * * * *   PATH_TO_APPLICATION/bin/console mh1:cron:run
```

## Config

```yaml
# config/packages/mh1_cron.yaml
mh1_cron:
    service: null # override job service with a custom service
    log_service: null # override logging service
    check_interval: 1000 # milliseconds to wait between the checks if a process is running (must be greater than 1), see below
    execution_time_zone: null # use a custom time zone for job scheduling, the default is the PHP default timezone
    lock_prefix: '' # prefix of the lock names, the default is empty string
    php_executable_path: null # use a custom path to php executable. e.g. /usr/local/php/bin/php
```

Twice `check_interval` is also how long a runner waits, once per run and before it starts any job, when the last
report of a stalled job has no end time while the lock of its command is free (see
[Stalled job executions](#stalled-job-executions)). The wait repeats on every run for as long as the open report of a
killed run is the last report of a job that is not due: with the default of 1000 ms, that is 2 seconds a minute. A
large value delays every job of those runs.

The runner takes the current time from the service `Symfony\Component\Clock\ClockInterface`, which FrameworkBundle
provides, and waits for the end of a stalled job's run through it.

#### Custom job service

A custom job service extends `MH1\CronBundle\Service\AbstractCronJobService`.

```yaml
# config/packages/mh1_cron.yaml
mh1_cron:
    service: App\Service\CustomCronJobService
```

#### Different logging service

```yaml
# config/packages/mh1_cron.yaml
mh1_cron:
    log_service: App\Service\CustomLogService
```


#### Wait half a second (instead of one second) between the checkRunning calls

```yaml
# config/packages/mh1_cron.yaml
mh1_cron:
    check_interval: 500
```

#### Use a custom time zone to check for due time

Every PHP supported timezone string is valid https://www.php.net/manual/en/timezones.php

```yaml
# config/packages/mh1_cron.yaml
mh1_cron:
    execution_time_zone: 'UTC'
```
```yaml
# config/packages/mh1_cron.yaml
mh1_cron:
    execution_time_zone: 'Europe/Berlin'
```

#### Prefix lock name

The symfony lock component uses the commands name (`app:run`) as the name for the lock.

If you want to run the same command in different deployments or folders on the same system you have to use 
this parameter to prefix the name of the locks, e.g. `instance1:app:run`, `instance2:app:run`.

```yaml
# config/packages/mh1_cron.yaml
mh1_cron:
    lock_prefix: 'second_instance'
```

#### Use a custom path to php executable

```yaml
# config/packages/mh1_cron.yaml
mh1_cron:
    php_executable_path: '/usr/local/php/bin/php'
```

## Upgrading from 2.x

- PHP 8.5, Symfony 7.4, Doctrine ORM 3.8, DBAL 4.6 and DoctrineBundle 3.4 are required. PHP 8.2 to 8.4,
  Symfony 6.4, ORM 2 and DoctrineBundle 2 are no longer supported.
- `MH1\CronBundle\Helper\DateTimeHelper` is removed. The services take the current time from a clock, a new
  constructor argument: `AbstractCronJobService::__construct()` takes a `Symfony\Component\Clock\ClockInterface`
  second and `DoctrineCronJobService::__construct()` third, after the entity manager, and they also wait through it.
  `DoctrineCronJobLogService` takes a `Psr\Clock\ClockInterface` after the entity manager. Autowiring passes
  FrameworkBundle's clock.
- `DoctrineCronJobService::__construct()` also takes the `CronCommandHelperServiceInterface` and the
  `Symfony\Component\Lock\LockFactory` after the clock, to check the lock of a run without end time, and an optional
  `Psr\Log\LoggerInterface` last, which autowiring fills with the application's logger.
- `CronJobProcess::__construct()` calls its second parameter `$report` instead of `$log`, which matters to callers
  that pass it by name.
- `Mh1CronJobReportRepository::findLastExecutionByJob()` orders by start time and returns the report that started
  last, which can be one without end time; 2.x ordered by end time. The new `findLastFinishedExecutionByJob()` returns
  the report that ended last.
- The `cronJob` association of `Mh1CronJobReport` names its inverse side `reports`, the field `Mh1CronJob` has,
  instead of the missing `cronJobReports`, so `doctrine:schema:validate` passes. The database schema does not change.
- The package no longer contains `config/bundles.php` and `config/packages/doctrine.yaml`. The extension adds the
  Doctrine mapping and types without them; an application that referenced either file drops the reference.
- The report times `startTime` and `endTime` are mapped to the bundle's type `mh1_cron_utc_datetime` instead of
  `datetime`, with the same `DATETIME` column, so the schema does not change. Doctrine writes and hydrates them in
  UTC, whatever the application maps `datetime` to and whatever PHP's default time zone. A DQL parameter compared
  with them is converted with the type it is given: without one, as in a cleanup that deletes the reports older than
  a date, a `DateTime` goes through the application's `datetime` type and a `DateTimeImmutable` through
  `datetime_immutable`. Give such a parameter the type `mh1_cron_utc_datetime` to compare in UTC.
- A stalled job is no longer started while its last run still goes on. A report without end time counts as a run
  that goes on while its command's lock is held. With the lock free, the runner waits twice `check_interval`, once
  per run, for the runner that started the run to record its end, and judges the job by that end time; a report
  still without one, after a killed run or for a command that does not extend `AbstractCronCommand`, leaves the job
  to be judged by the latest end time of its reports. See [Stalled job executions](#stalled-job-executions).
- `Mh1CronJobReport` belongs to an `Mh1CronJob`: its constructor and `setCronJob()` throw an
  `InvalidArgumentException` for any other `CronJobInterface`.
- The classes declare native types, and their subclasses must match them: the properties of `Mh1CronJob`,
  `Mh1CronJobReport` and `AbstractCronJobService` are typed and the latter's readonly, with `$checkInterval`
  protected; `AbstractCronCommand` has a readonly `CronCommandHelperServiceInterface $helperService` and an `int`
  constant `SKIPPED`.
- These classes are final: `MH1CronBundle`, `MH1CronExtension`, `Configuration`, `CronRunCommand`,
  `CronJobProcess`, `Mh1CronJobRepository`, `Mh1CronJobReportRepository`, `CronCommandHelperService`,
  `DoctrineCronJobService` and `DoctrineCronJobLogService`.

## Development

```bash
composer update
vendor/bin/phpstan analyse
vendor/bin/rector process --dry-run
vendor/bin/phpunit
```

The functional tests run the bundle in `tests/Functional/TestKernel.php` on an SQLite file, and start jobs through
`tests/Functional/bin/console`.
