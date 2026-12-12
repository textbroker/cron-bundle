<?php

declare(strict_types=1);

namespace MH1\CronBundle\Tests\Functional;

use Closure;
use DateTimeZone;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Clock\MockClock;

/**
 * A mock clock that runs a callback each time it is asked to sleep, to change the database while the code under test
 * waits.
 */
final readonly class SleepCallbackClock implements ClockInterface
{
    /**
     * @param Closure(): void $onSleep
     */
    public function __construct(
        private MockClock $clock,
        private Closure $onSleep,
    ) {
    }

    #[\Override]
    public function now(): DatePoint
    {
        return $this->clock->now();
    }

    #[\Override]
    public function sleep(float|int $seconds): void
    {
        $this->clock->sleep($seconds);
        ($this->onSleep)();
    }

    #[\Override]
    public function withTimeZone(DateTimeZone|string $timezone): static
    {
        return clone($this, ['clock' => $this->clock->withTimeZone($timezone)]);
    }
}
