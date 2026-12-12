<?php

declare(strict_types=1);

namespace MH1\CronBundle\Tests\Unit\Doctrine;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Exception\InvalidFormat;
use Doctrine\DBAL\Types\Exception\InvalidType;
use MH1\CronBundle\Doctrine\UtcDateTimeType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UtcDateTimeTypeTest extends TestCase
{
    private string $defaultTimeZone;

    #[\Override]
    protected function setUp(): void
    {
        $this->defaultTimeZone = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');
    }

    #[\Override]
    protected function tearDown(): void
    {
        date_default_timezone_set($this->defaultTimeZone);
    }

    /**
     * @return iterable<string, array{AbstractPlatform}>
     */
    public static function providePlatforms(): iterable
    {
        yield 'MySQL' => [new MySQLPlatform()];
        yield 'SQLite' => [new SQLitePlatform()];
    }

    #[DataProvider('providePlatforms')]
    public function testColumnIsAPlainDatetime(AbstractPlatform $platform): void
    {
        self::assertSame('DATETIME', new UtcDateTimeType()->getSQLDeclaration([], $platform));
    }

    public function testValueIsStoredInUtc(): void
    {
        $platform = new MySQLPlatform();
        $berlin = new DateTime('2026-07-01 12:00:00', new DateTimeZone('Europe/Berlin'));

        self::assertSame('2026-07-01 10:00:00', new UtcDateTimeType()->convertToDatabaseValue($berlin, $platform));
        self::assertSame('Europe/Berlin', $berlin->getTimezone()->getName());
        self::assertSame('2026-07-01 10:00:00', new UtcDateTimeType()->convertToDatabaseValue(DateTimeImmutable::createFromMutable($berlin), $platform));
        self::assertNull(new UtcDateTimeType()->convertToDatabaseValue(null, $platform));
    }

    public function testOnlyDatesAreStored(): void
    {
        $this->expectException(InvalidType::class);

        new UtcDateTimeType()->convertToDatabaseValue('2026-07-01 10:00:00', new MySQLPlatform());
    }

    public function testValueIsReadInUtc(): void
    {
        $dateTime = new UtcDateTimeType()->convertToPHPValue('2026-07-01 10:00:00', new MySQLPlatform());

        self::assertInstanceOf(DateTime::class, $dateTime);
        self::assertSame('2026-07-01T10:00:00+00:00', $dateTime->format(\DATE_ATOM));
        self::assertNull(new UtcDateTimeType()->convertToPHPValue(null, new MySQLPlatform()));
    }

    public function testDateTimeIsReadAsItIs(): void
    {
        $dateTime = new DateTime();

        self::assertSame($dateTime, new UtcDateTimeType()->convertToPHPValue($dateTime, new MySQLPlatform()));
    }

    public function testMalformedValueIsNotRead(): void
    {
        $this->expectException(InvalidFormat::class);

        new UtcDateTimeType()->convertToPHPValue('2026-07-01', new MySQLPlatform());
    }

    public function testNonStringValueIsNotRead(): void
    {
        $this->expectException(InvalidType::class);

        new UtcDateTimeType()->convertToPHPValue(20260701, new MySQLPlatform());
    }
}
