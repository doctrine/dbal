<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Types;

use DateTime;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\Deprecations\Deprecation;
use Exception;

use function is_string;
use function trim;

/**
 * Mutable variant of {@see VarDateTimeImmutableType}.
 *
 * @deprecated Use {@see VarDateTimeImmutableType} instead.
 */
class VarDateTimeType extends DateTimeType
{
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

        if (is_string($value) && trim($value) === '') {
            // An empty string would otherwise be parsed as the current time.
            throw ValueNotConvertible::new($value, DateTime::class, 'Empty string is not a valid date/time value.');
        }

        try {
            $dateTime = new DateTime($value);
        } catch (Exception $e) {
            throw ValueNotConvertible::new($value, DateTime::class, $e->getMessage(), $e);
        }

        return $dateTime;
    }

    protected function triggerDeprecation(): void
    {
        Deprecation::trigger(
            'doctrine/dbal',
            'https://github.com/doctrine/dbal/pull/7575',
            'The "%s" type is deprecated. Use the "%s" type instead.',
            self::class,
            VarDateTimeImmutableType::class,
        );
    }
}
