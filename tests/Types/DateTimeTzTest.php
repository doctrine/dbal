<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Types;

use DateTime;
use DateTimeZone;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\DateTimeTzType;
use Doctrine\Deprecations\PHPUnit\VerifyDeprecations;

/** @extends BaseDateTypeTestCase<DateTimeTzType> */
class DateTimeTzTest extends BaseDateTypeTestCase
{
    use VerifyDeprecations;

    protected function setUp(): void
    {
        $this->type = new DateTimeTzType();

        parent::setUp();

        $this->platform->method('getDateTimeTzFormatString')
            ->willReturn('Y-m-d H:i:s');
    }

    public function testDateTimeConvertsToDatabaseValue(): void
    {
        $date = new DateTime('1985-09-01 10:10:10');

        $expected = $date->format($this->platform->getDateTimeTzFormatString());
        $actual   = $this->type->convertToDatabaseValue($date, $this->platform);

        self::assertEquals($expected, $actual);
    }

    public function testConvertsOffsetWithSecondsPartToDatabaseValueInUtc(): void
    {
        // Europe/Amsterdam was UTC+00:19:32 in 1900, before standard time.
        $date = new DateTime('1900-01-01 12:00:00', new DateTimeZone('Europe/Amsterdam'));

        $platform = self::createStub(AbstractPlatform::class);
        $platform->method('getDateTimeTzFormatString')
            ->willReturn('Y-m-d H:i:sO');

        self::assertSame(
            '1900-01-01 11:40:28+0000',
            $this->type->convertToDatabaseValue($date, $platform),
        );
        self::assertSame('1900-01-01 12:00:00', $date->format('Y-m-d H:i:s'));
    }

    public function testDateTimeConvertsToPHPValue(): void
    {
        // Birthday of jwage and also birthday of Doctrine. Send him a present ;)
        $date = $this->type->convertToPHPValue('1985-09-01 00:00:00', $this->platform);
        self::assertInstanceOf(DateTime::class, $date);
        self::assertEquals('1985-09-01 00:00:00', $date->format('Y-m-d H:i:s'));
    }

    public function testInvalidDateFormatConversion(): void
    {
        $this->expectException(ConversionException::class);
        $this->type->convertToPHPValue('abcdefg', $this->platform);
    }

    public function testIsDeprecated(): void
    {
        $this->expectDeprecationWithIdentifier('https://github.com/doctrine/dbal/pull/7575');

        $this->type->convertToPHPValue('1985-09-01 00:00:00', $this->platform);
    }
}
