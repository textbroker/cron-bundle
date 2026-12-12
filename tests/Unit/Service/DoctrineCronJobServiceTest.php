<?php

declare(strict_types=1);

namespace MH1\CronBundle\Tests\Unit\Service;

use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use MH1\CronBundle\Entity\Mh1CronJob;
use MH1\CronBundle\Service\CronCommandHelperServiceInterface;
use MH1\CronBundle\Service\CronJobLogServiceInterface;
use MH1\CronBundle\Service\DoctrineCronJobService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class DoctrineCronJobServiceTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string|null, string}>
     */
    public static function provideCreateProcess(): iterable
    {
        yield 'without path' => ['', null, '"" \'app:test:runner\''];
        yield 'without php path' => ['/var/www/app/bin/console', null, '\'/var/www/app/bin/console\' \'app:test:runner\''];
        yield 'with an empty php path' => ['/var/www/app/bin/console', '', '\'/var/www/app/bin/console\' \'app:test:runner\''];
        yield 'php path' => [
            '/var/www/app/bin/console',
            '/usr/local/php/bin/php',
            '\'/usr/local/php/bin/php\' \'/var/www/app/bin/console\' \'app:test:runner\'',
        ];
    }

    #[DataProvider('provideCreateProcess')]
    public function testCreateProcess(string $consolePath, ?string $phpPath, string $expectedCommandLine): void
    {
        $service = $this->createService($consolePath, 1000, $phpPath);

        $process = $service->createProcess(new Mh1CronJob()->setCommand('app:test:runner'));

        self::assertSame($expectedCommandLine, $process->getCommandLine());
    }

    public function testCheckIntervalMustBeGreaterThanOneMillisecond(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('checkInterval must be greater than 1 millisecond to prevent errors');

        $this->createService('', 1);
    }

    private function createService(string $consolePath, int $checkInterval, ?string $phpPath = null): DoctrineCronJobService
    {
        return new DoctrineCronJobService(
            self::createStub(CronJobLogServiceInterface::class),
            self::createStub(EntityManagerInterface::class),
            new MockClock(),
            self::createStub(CronCommandHelperServiceInterface::class),
            new LockFactory(new InMemoryStore()),
            $consolePath,
            $checkInterval,
            'UTC',
            $phpPath,
        );
    }
}
