<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Schema\Introspection;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Introspection\IntrospectingSchemaProvider;
use Doctrine\DBAL\Schema\Metadata\MetadataProvider;
use Doctrine\DBAL\Schema\Metadata\TableColumnMetadataRow;
use Doctrine\DBAL\Schema\SchemaConfig;
use Doctrine\DBAL\Types\Types;
use Doctrine\Deprecations\PHPUnit\VerifyDeprecations;
use PHPUnit\Framework\TestCase;

final class IntrospectingSchemaProviderTest extends TestCase
{
    use VerifyDeprecations;

    public function testGetUniqueConstraintsForTableWithoutMetadataSupport(): void
    {
        $this->expectDeprecationWithIdentifier('https://github.com/doctrine/dbal/pull/7461');

        self::assertSame(
            [],
            $this->createProvider()->getUniqueConstraintsForTable(null, 'orders'),
        );
    }

    public function testGetTableWithoutUniqueConstraintMetadataSupport(): void
    {
        $metadataProvider = self::createStub(MetadataProvider::class);
        $metadataProvider->method('getTableColumnsForTable')
            ->willReturn([
                new TableColumnMetadataRow(
                    null,
                    'orders',
                    Column::editor()
                        ->setUnquotedName('id')
                        ->setTypeName(Types::INTEGER)
                        ->create(),
                ),
            ]);

        $provider = new IntrospectingSchemaProvider(
            $metadataProvider,
            null,
            (new SchemaConfig())->toTableConfiguration(),
        );

        $this->expectDeprecationWithIdentifier('https://github.com/doctrine/dbal/pull/7461');

        $table = $provider->getTable(null, 'orders');
        self::assertNotNull($table);

        self::assertSame([], $table->getUniqueConstraints());
    }

    public function testGetAllTablesWithoutUniqueConstraintMetadataSupport(): void
    {
        $this->expectDeprecationWithIdentifier('https://github.com/doctrine/dbal/pull/7461');

        self::assertSame([], $this->createProvider()->getAllTables());
    }

    private function createProvider(): IntrospectingSchemaProvider
    {
        return new IntrospectingSchemaProvider(
            self::createStub(MetadataProvider::class),
            null,
            (new SchemaConfig())->toTableConfiguration(),
        );
    }
}
