<?php

declare(strict_types=1);

namespace MH1\CronBundle\Tests\Unit\Command;

use MH1\CronBundle\Command\AbstractCronCommand;
use MH1\CronBundle\Service\CronCommandHelperService;
use MH1\CronBundle\Service\CronCommandHelperServiceInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class AbstractCronCommandTest extends TestCase
{
    public function testCommandRunsWhileNoOtherInstanceRuns(): void
    {
        $tester = new CommandTester($this->createCommand(new CronCommandHelperService(new LockFactory(new InMemoryStore()))));

        self::assertSame(7, $tester->execute([]));
        self::assertSame('ran' . \PHP_EOL, $tester->getDisplay());
    }

    public function testCommandIsSkippedWhileAnotherInstanceRuns(): void
    {
        $lockFactory = new LockFactory(new InMemoryStore());
        $runningInstance = new CronCommandHelperService($lockFactory, 'prefix_');
        self::assertTrue($runningInstance->lockCommand('app:test'));

        $tester = new CommandTester($this->createCommand(new CronCommandHelperService($lockFactory, 'prefix_')));

        self::assertSame(AbstractCronCommand::SKIPPED, $tester->execute([]));
        self::assertSame('The command is already running in another process.' . \PHP_EOL, $tester->getDisplay());
    }

    private function createCommand(CronCommandHelperServiceInterface $helperService): AbstractCronCommand
    {
        return new class($helperService, 'app:test') extends AbstractCronCommand {
            #[\Override]
            protected function executeCronCommand(InputInterface $input, OutputInterface $output): int
            {
                $output->writeln('ran');

                return 7;
            }
        };
    }
}
