<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Schema\Metadata;

use Doctrine\Deprecations\Deprecation;

use function func_num_args;

/**
 * A row of metadata describing a primary key constraint column.
 */
final readonly class PrimaryKeyConstraintColumnRow
{
    /**
     * @param ?non-empty-string $schemaName
     * @param non-empty-string  $tableName
     * @param ?non-empty-string $constraintName
     * @param non-empty-string  $columnName
     * @param ?non-empty-string $backingIndexName
     */
    public function __construct(
        private ?string $schemaName,
        private string $tableName,
        private ?string $constraintName,
        private bool $isClustered,
        private string $columnName,
        private ?string $backingIndexName = null,
    ) {
        if (func_num_args() < 6) {
            Deprecation::trigger(
                'doctrine/dbal',
                'https://github.com/doctrine/dbal/pull/7658',
                'Not passing $backingIndexName to %s() is deprecated.',
                __METHOD__,
            );
        }
    }

    /** @return ?non-empty-string */
    public function getSchemaName(): ?string
    {
        return $this->schemaName;
    }

    /** @return non-empty-string */
    public function getTableName(): string
    {
        return $this->tableName;
    }

    /** @return ?non-empty-string */
    public function getConstraintName(): ?string
    {
        return $this->constraintName;
    }

    public function isClustered(): bool
    {
        return $this->isClustered;
    }

    /** @return non-empty-string */
    public function getColumnName(): string
    {
        return $this->columnName;
    }

    /** @return ?non-empty-string */
    public function getBackingIndexName(): ?string
    {
        return $this->backingIndexName;
    }
}
