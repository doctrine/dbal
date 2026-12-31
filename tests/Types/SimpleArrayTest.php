<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Types;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\SimpleArrayType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

use function base64_encode;
use function fopen;

final class SimpleArrayTest extends TestCase
{
    private AbstractPlatform&Stub $platform;
    private SimpleArrayType $type;

    protected function setUp(): void
    {
        $this->platform = self::createStub(AbstractPlatform::class);
        $this->type     = new SimpleArrayType();
    }

    /** @param list<string> $phpValue */
    #[DataProvider('valueProvider')]
    public function testArrayConvertsToDatabaseValue(array $phpValue, ?string $databaseValue): void
    {
        self::assertSame($databaseValue, $this->type->convertToDatabaseValue($phpValue, $this->platform));
    }

    /** @param list<string> $phpValue */
    #[DataProvider('valueProvider')]
    public function testDatabaseValueConvertsToArray(array $phpValue, ?string $databaseValue): void
    {
        self::assertSame($phpValue, $this->type->convertToPHPValue($databaseValue, $this->platform));
    }

    /** @return iterable<string, array{list<string>, ?string}> */
    public static function valueProvider(): iterable
    {
        yield 'no values' => [[], null];
        yield 'one value' => [['foo'], 'foo'];
        yield 'more values' => [['foo', 'bar', 'baz'], 'foo,bar,baz'];
    }

    public function testNullConvertsToDatabaseNull(): void
    {
        self::assertNull($this->type->convertToDatabaseValue(null, $this->platform));
    }

    public function testResourceConvertsToArray(): void
    {
        $databaseValue = fopen('data://text/plain;base64,' . base64_encode('foo,bar'), 'r');

        self::assertSame(['foo', 'bar'], $this->type->convertToPHPValue($databaseValue, $this->platform));
    }
}
