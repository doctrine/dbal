<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Functional;

use BcMath\Number;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Tests\FunctionalTestCase;
use Doctrine\DBAL\Tests\TestUtil;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

use function date_default_timezone_get;
use function date_default_timezone_set;
use function implode;
use function str_contains;
use function str_repeat;

class TypeConversionTest extends FunctionalTestCase
{
    private static int $typeCounter = 0;

    protected function setUp(): void
    {
        $table = Table::editor()
            ->setUnquotedName('type_conversion')
            ->setColumns(
                Column::editor()
                    ->setUnquotedName('id')
                    ->setTypeName(Types::INTEGER)
                    ->create(),
                Column::editor()
                    ->setUnquotedName('test_string')
                    ->setTypeName(Types::STRING)
                    ->setLength(16)
                    ->setNotNull(false)
                    ->create(),
                Column::editor()
                    ->setUnquotedName('test_boolean')
                    ->setTypeName(Types::BOOLEAN)
                    ->setNotNull(false)
                    ->create(),
                Column::editor()
                    ->setUnquotedName('test_bigint')
                    ->setTypeName(Types::BIGINT)
                    ->setNotNull(false)
                    ->create(),
                Column::editor()
                    ->setUnquotedName('test_smallint')
                    ->setTypeName(Types::SMALLINT)
                    ->setNotNull(false)
                    ->create(),
                Column::editor()
                    ->setUnquotedName('test_datetime_immutable')
                    ->setTypeName(Types::DATETIME_IMMUTABLE)
                    ->setNotNull(false)
                    ->create(),
                Column::editor()
                    ->setUnquotedName('test_datetime_utc')
                    ->setTypeName(Types::DATETIME_UTC_MUTABLE)
                    ->setNotNull(false)
                    ->create(),
                Column::editor()
                    ->setUnquotedName('test_datetime_utc_immutable')
                    ->setTypeName(Types::DATETIME_UTC_IMMUTABLE)
                    ->setNotNull(false)
                    ->create(),
                Column::editor()
                    ->setUnquotedName('test_datetimetz_immutable')
                    ->setTypeName(Types::DATETIMETZ_IMMUTABLE)
                    ->setNotNull(false)
                    ->create(),
                Column::editor()
                    ->setUnquotedName('test_date_immutable')
                    ->setTypeName(Types::DATE_IMMUTABLE)
                    ->setNotNull(false)
                    ->create(),
                Column::editor()
                    ->setUnquotedName('test_time_immutable')
                    ->setTypeName(Types::TIME_IMMUTABLE)
                    ->setNotNull(false)
                    ->create(),
                Column::editor()
                    ->setUnquotedName('test_text')
                    ->setTypeName(Types::TEXT)
                    ->setNotNull(false)
                    ->create(),
                Column::editor()
                    ->setUnquotedName('test_json')
                    ->setTypeName(Types::JSON)
                    ->setNotNull(false)
                    ->create(),
                Column::editor()
                    ->setUnquotedName('test_float')
                    ->setTypeName(Types::FLOAT)
                    ->setNotNull(false)
                    ->create(),
                Column::editor()
                    ->setUnquotedName('test_smallfloat')
                    ->setTypeName(Types::SMALLFLOAT)
                    ->setNotNull(false)
                    ->create(),
                Column::editor()
                    ->setUnquotedName('test_decimal')
                    ->setTypeName(Types::DECIMAL)
                    ->setNotNull(false)
                    ->setPrecision(10)
                    ->setScale(2)
                    ->create(),
                Column::editor()
                    ->setUnquotedName('test_number')
                    ->setTypeName(Types::NUMBER)
                    ->setNotNull(false)
                    ->setPrecision(10)
                    ->setScale(2)
                    ->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()
                    ->setUnquotedColumnNames('id')
                    ->create(),
            )
            ->create();

        $this->dropAndCreateTable($table);
    }

    #[DataProvider('booleanProvider')]
    public function testIdempotentConversionToBoolean(string $type, mixed $originalValue): void
    {
        $dbValue = $this->processValue($type, $originalValue);

        self::assertIsBool($dbValue);
        self::assertEquals($originalValue, $dbValue);
    }

    /** @return array<string, array{string, mixed}> */
    public static function booleanProvider(): iterable
    {
        return [
            'true' => [Types::BOOLEAN, true],
            'false' => [Types::BOOLEAN, false],
        ];
    }

    #[DataProvider('integerProvider')]
    public function testIdempotentConversionToInteger(string $type, mixed $originalValue): void
    {
        $dbValue = $this->processValue($type, $originalValue);

        self::assertIsInt($dbValue);
        self::assertEquals($originalValue, $dbValue);
    }

    /** @return array<string, array{string, mixed}> */
    public static function integerProvider(): iterable
    {
        return [
            'smallint' => [Types::SMALLINT, 123],
        ];
    }

    #[DataProvider('floatProvider')]
    public function testIdempotentConversionToFloat(string $type, mixed $originalValue): void
    {
        $dbValue = $this->processValue($type, $originalValue);

        self::assertIsFloat($dbValue);
        self::assertEquals($originalValue, $dbValue);
    }

    /** @return array<string, array{string, mixed}> */
    public static function floatProvider(): iterable
    {
        return [
            'float' => [Types::FLOAT, 1.5],
            'smallfloat' => [Types::SMALLFLOAT, 1.5],
        ];
    }

    #[DataProvider('toStringProvider')]
    public function testIdempotentConversionToString(string $type, mixed $originalValue): void
    {
        if ($type === Types::TEXT && TestUtil::isDriverOneOf('pdo_oci')) {
            // inserting BLOBs as streams on Oracle requires Oracle-specific SQL syntax which is currently not supported
            // see http://php.net/manual/en/pdo.lobs.php#example-1035
            self::markTestSkipped("DBAL doesn't support storing LOBs represented as streams using PDO_OCI");
        }

        $dbValue = $this->processValue($type, $originalValue);

        self::assertIsString($dbValue);
        self::assertEquals($originalValue, $dbValue);
    }

    /** @return array<string, array{string, mixed}> */
    public static function toStringProvider(): iterable
    {
        return [
            'string' => [Types::STRING, 'ABCDEFGabcdefg'],
            'text' => [Types::TEXT, str_repeat('foo ', 1000)],
        ];
    }

    public function testIdempotentConversionToArray(): void
    {
        self::assertEquals(['foo' => 'bar'], $this->processValue('json', ['foo' => 'bar']));
    }

    #[DataProvider('toDateTimeImmutableProvider')]
    public function testIdempotentConversionToDateTime(string $type, DateTimeImmutable $originalValue): void
    {
        $dbValue = $this->processValue($type, $originalValue);

        self::assertInstanceOf(DateTimeImmutable::class, $dbValue);

        if ($type === Types::DATETIMETZ_IMMUTABLE) {
            return;
        }

        self::assertEquals($originalValue, $dbValue);
        self::assertEquals(
            $originalValue->getTimezone(),
            $dbValue->getTimezone(),
        );
    }

    /** @return array<string, array{string, DateTimeImmutable}> */
    public static function toDateTimeImmutableProvider(): iterable
    {
        return [
            'datetime' => [Types::DATETIME_IMMUTABLE, new DateTimeImmutable('2010-04-05 10:10:10')],
            'datetimetz' => [Types::DATETIMETZ_IMMUTABLE, new DateTimeImmutable('2010-04-05 10:10:10')],
            'date' => [Types::DATE_IMMUTABLE, new DateTimeImmutable('2010-04-05')],
            'time' => [Types::TIME_IMMUTABLE, new DateTimeImmutable('1970-01-01 10:10:10')],
        ];
    }

    #[DataProvider('toUtcDateTimeProvider')]
    public function testConversionToUtcDateTime(
        string $type,
        DateTimeInterface $originalValue,
        DateTimeInterface $expectedDate,
    ): void {
        $oldTimeZone = date_default_timezone_get();
        // A timezone that is neither UTC nor one of the input timezones.
        date_default_timezone_set('Europe/Berlin');

        try {
            $dbValue = $this->processValue($type, $originalValue);
        } finally {
            date_default_timezone_set($oldTimeZone);
        }

        self::assertInstanceOf(DateTimeInterface::class, $dbValue);
        self::assertInstanceOf($expectedDate::class, $dbValue);

        self::assertSame($originalValue->getTimestamp(), $dbValue->getTimestamp());
        self::assertSame('UTC', $dbValue->getTimezone()->getName());
        self::assertEquals($expectedDate, $dbValue);
    }

    /** @return Generator<string, array{string, DateTimeInterface, DateTimeInterface}> */
    public static function toUtcDateTimeProvider(): Generator
    {
        $referenceDate = '2010-04-05 10:10:10';
        $timezones     = [
            ['+05:00', '2010-04-05 05:10:10'],
            ['America/Vancouver', '2010-04-05 17:10:10'],
        ];

        foreach ($timezones as [$tz, $utcTime]) {
            yield implode(' ', [Types::DATETIME_UTC_MUTABLE, $tz]) => [
                Types::DATETIME_UTC_MUTABLE,
                new DateTime($referenceDate, new DateTimeZone($tz)),
                new DateTime($utcTime, new DateTimeZone('UTC')),
            ];

            yield implode(' ', [Types::DATETIME_UTC_IMMUTABLE, $tz]) => [
                Types::DATETIME_UTC_IMMUTABLE,
                new DateTimeImmutable($referenceDate, new DateTimeZone($tz)),
                new DateTimeImmutable($utcTime, new DateTimeZone('UTC')),
            ];
        }
    }

    public function testDateTimeTzWithOffsetSecondsPart(): void
    {
        $format = $this->connection->getDatabasePlatform()->getDateTimeTzFormatString();
        if (! str_contains($format, 'O') && ! str_contains($format, 'P')) {
            self::markTestSkipped('The platform does not store the time zone offset.');
        }

        // Europe/Amsterdam was UTC+00:19:32 in 1900, before standard time.
        $originalValue = new DateTimeImmutable('1900-01-01 12:00:00', new DateTimeZone('Europe/Amsterdam'));
        $dbValue       = $this->processValue(Types::DATETIMETZ_IMMUTABLE, $originalValue);

        self::assertInstanceOf(DateTimeImmutable::class, $dbValue);
        self::assertSame($originalValue->getTimestamp(), $dbValue->getTimestamp());
    }

    public function testDecimal(): void
    {
        self::assertSame('13.37', $this->processValue(Types::DECIMAL, '13.37'));
    }

    #[RequiresPhp('>= 8.4')]
    #[RequiresPhpExtension('bcmath')]
    public function testNumber(): void
    {
        $originalValue = new Number('13.37');
        $dbValue       = $this->processValue(Types::NUMBER, $originalValue);

        self::assertSame(0, $originalValue <=> $dbValue);
    }

    private function processValue(string $type, mixed $originalValue): mixed
    {
        $columnName     = 'test_' . $type;
        $typeInstance   = Type::getType($type);
        $insertionValue = $typeInstance->convertToDatabaseValue(
            $originalValue,
            $this->connection->getDatabasePlatform(),
        );

        $this->connection->insert('type_conversion', ['id' => ++self::$typeCounter, $columnName => $insertionValue]);

        $sql = 'SELECT ' . $columnName . ' FROM type_conversion WHERE id = ' . self::$typeCounter;

        return $typeInstance->convertToPHPValue(
            $this->connection->fetchOne($sql),
            $this->connection->getDatabasePlatform(),
        );
    }
}
