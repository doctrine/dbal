<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Types;

use DateTime;
use DateTimeZone;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidFormat;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\Deprecations\Deprecation;

use function preg_match;

/**
 * Mutable variant of {@see DateTimeTzImmutableType}.
 *
 * @deprecated Use {@see DateTimeTzImmutableType} instead.
 */
class DateTimeTzType extends Type implements PhpDateTimeMappingType
{
    /**
     * {@inheritDoc}
     */
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        $this->triggerDeprecation();

        return $platform->getDateTimeTzTypeDeclarationSQL($column);
    }

    /**
     * @param T $value
     *
     * @return (T is null ? null : string)
     *
     * @template T
     */
    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        $this->triggerDeprecation();

        if ($value === null) {
            return $value;
        }

        if ($value instanceof DateTime) {
            $format = $platform->getDateTimeTzFormatString();

            // The O and P format specifiers only carry whole minutes of the
            // offset. An offset with a seconds part, as time zones had before
            // standard time, would shift the stored moment, so such a value
            // is written in UTC instead.
            if ($value->getOffset() % 60 !== 0 && preg_match('/(?<!\\\\)[OP]/', $format) === 1) {
                $value = (clone $value)->setTimezone(new DateTimeZone('UTC'));
            }

            return $value->format($format);
        }

        throw InvalidType::new(
            $value,
            static::class,
            ['null', DateTime::class],
        );
    }

    /**
     * @param T $value
     *
     * @return (T is null ? null : DateTime)
     *
     * @template T
     */
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?DateTime
    {
        $this->triggerDeprecation();

        if ($value === null || $value instanceof DateTime) {
            return $value;
        }

        $dateTime = DateTime::createFromFormat($platform->getDateTimeTzFormatString(), $value);
        if ($dateTime !== false) {
            return $dateTime;
        }

        throw InvalidFormat::new(
            $value,
            static::class,
            $platform->getDateTimeTzFormatString(),
        );
    }

    private function triggerDeprecation(): void
    {
        Deprecation::trigger(
            'doctrine/dbal',
            'https://github.com/doctrine/dbal/pull/7575',
            'The "%s" type is deprecated. Use the "%s" type instead.',
            self::class,
            DateTimeTzImmutableType::class,
        );
    }
}
