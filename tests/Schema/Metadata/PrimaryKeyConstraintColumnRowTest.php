<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Schema\Metadata;

use Doctrine\DBAL\Schema\Metadata\PrimaryKeyConstraintColumnRow;
use Doctrine\Deprecations\PHPUnit\VerifyDeprecations;
use PHPUnit\Framework\TestCase;

class PrimaryKeyConstraintColumnRowTest extends TestCase
{
    use VerifyDeprecations;

    public function testCreateWithoutBackingIndexName(): void
    {
        $this->expectDeprecationWithIdentifier('https://github.com/doctrine/dbal/pull/7658');

        new PrimaryKeyConstraintColumnRow(
            schemaName: null,
            tableName: 'orders',
            constraintName: 'orders_pk',
            isClustered: true,
            columnName: 'id',
        );
    }
}
