<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Schema\Metadata;

use Doctrine\DBAL\Exception\InvalidArgumentException;
use Doctrine\DBAL\Schema\Metadata\UniqueConstraintColumnMetadataRow;
use Doctrine\DBAL\Schema\ObjectOrigin;
use Doctrine\Deprecations\PHPUnit\VerifyDeprecations;
use PHPUnit\Framework\TestCase;

class UniqueConstraintColumnMetadataRowTest extends TestCase
{
    use VerifyDeprecations;

    public function testNeitherIdNorName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new UniqueConstraintColumnMetadataRow(
            schemaName: null,
            tableName: 'orders',
            id: null,
            name: null,
            columnName: 'user_id',
            isClustered: false,
            origin: ObjectOrigin::DECLARED,
            backingIndexName: null,
        );
    }

    public function testCreateWithoutBackingIndexName(): void
    {
        $this->expectDeprecationWithIdentifier('https://github.com/doctrine/dbal/pull/7658');

        new UniqueConstraintColumnMetadataRow(
            schemaName: null,
            tableName: 'orders',
            id: null,
            name: 'orders_user_id_uq',
            columnName: 'user_id',
            isClustered: false,
            origin: ObjectOrigin::DECLARED,
        );
    }
}
