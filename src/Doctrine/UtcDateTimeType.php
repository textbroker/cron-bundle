<?php

declare(strict_types=1);

namespace MH1\CronBundle\Doctrine;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidFormat;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Type;

/**
 * The type of the report times: a DATETIME column that holds UTC and reads back as a DateTime in UTC, whatever PHP's
 * default time zone. It extends Type, not DBAL's DateTimeType, which DBAL deprecates.
 */
final class UtcDateTimeType extends Type
{
    public const string NAME = 'mh1_cron_utc_datetime';

    #[\Override]
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform->getDateTimeTypeDeclarationSQL($column);
    }

    #[\Override]
    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)
                ->setTimezone(new DateTimeZone('UTC'))
                ->format($platform->getDateTimeFormatString());
        }

        throw InvalidType::new($value, self::class, ['null', DateTimeInterface::class]);
    }

    #[\Override]
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?DateTime
    {
        if ($value === null || $value instanceof DateTime) {
            return $value;
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::class, ['null', 'string', DateTime::class]);
        }

        $dateTime = DateTime::createFromFormat($platform->getDateTimeFormatString(), $value, new DateTimeZone('UTC'));
        if ($dateTime === false) {
            throw InvalidFormat::new($value, self::class, $platform->getDateTimeFormatString());
        }

        return $dateTime;
    }
}
