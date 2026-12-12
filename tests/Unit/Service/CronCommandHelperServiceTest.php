<?php

declare(strict_types=1);

namespace MH1\CronBundle\Tests\Unit\Service;

use MH1\CronBundle\Command\AbstractCronCommand;
use MH1\CronBundle\Service\CronCommandHelperService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class CronCommandHelperServiceTest extends TestCase
{
    private const string LOCK_PREFIX = 'sample_lockPrefix_';

    private LockFactory $lockFactory;

    #[\Override]
    protected function setUp(): void
    {
        $this->lockFactory = new LockFactory(new InMemoryStore());
    }

    public function testCommandIsLocked(): void
    {
        $output = new BufferedOutput();

        self::assertSame(AbstractCronCommand::SKIPPED, $this->createHelperService()->trackCommandIsLocked($output, 'app:cron:sample'));
        self::assertSame('The command is already running in another process.' . \PHP_EOL, $output->fetch());
    }

    public function testGetLockName(): void
    {
        self::assertSame(self::LOCK_PREFIX . 'app:cron:sample', $this->createHelperService()->getLockName('app:cron:sample'));
    }

    public function testLockCommand(): void
    {
        $runningInstance = $this->createHelperService();

        self::assertTrue($runningInstance->lockCommand('app:test'));
        self::assertFalse($this->createHelperService()->lockCommand('app:test'));
        self::assertTrue($this->createHelperService()->lockCommand('app:other'));
        self::assertTrue(new CronCommandHelperService($this->lockFactory, 'other_')->lockCommand('app:test'));
    }

    public function testReleaseCommand(): void
    {
        $runningInstance = $this->createHelperService();
        $runningInstance->releaseCommand();
        self::assertTrue($runningInstance->lockCommand('app:test'));

        $runningInstance->releaseCommand();

        self::assertTrue($this->createHelperService()->lockCommand('app:test'));
    }

    private function createHelperService(): CronCommandHelperService
    {
        return new CronCommandHelperService($this->lockFactory, self::LOCK_PREFIX);
    }
}
