<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Schema\Metadata;

use Doctrine\DBAL\Exception\InvalidArgumentException;
use Doctrine\DBAL\Schema\ObjectOrigin;
use Doctrine\Deprecations\Deprecation;

use function func_num_args;

/**
 * A row of metadata describing a unique constraint column.
 */
final readonly class UniqueConstraintColumnMetadataRow
{
    private int|string $id;

    /**
     * @param ?non-empty-string         $schemaName
     * @param non-empty-string          $tableName
     * @param int|non-empty-string|null $id               An identifier that groups the columns of the same
     *                                                    constraint. Most platforms always report a constraint name
     *                                                    (generating one when the constraint was declared unnamed),
     *                                                    so the name serves as the identifier. SQLite reports a
     *                                                    <code>null</code> constraint name, so this must be set
     *                                                    instead.
     * @param ?non-empty-string         $name
     * @param non-empty-string          $columnName
     * @param ?non-empty-string         $backingIndexName
     */
    public function __construct(
        private ?string $schemaName,
        private string $tableName,
        int|string|null $id,
        private ?string $name,
        private string $columnName,
        private bool $isClustered = false,
        private ObjectOrigin $origin = ObjectOrigin::DECLARED,
        private ?string $backingIndexName = null,
    ) {
        if (func_num_args() < 6) {
            Deprecation::trigger(
                'doctrine/dbal',
                'https://github.com/doctrine/dbal/pull/7591',
                'Not passing $isClustered to %s() is deprecated.',
                __METHOD__,
            );
        }

        if (func_num_args() < 7) {
            Deprecation::trigger(
                'doctrine/dbal',
                'https://github.com/doctrine/dbal/pull/7620',
                'Not passing $origin to %s() is deprecated.',
                __METHOD__,
            );
        }

        if (func_num_args() < 8) {
            Deprecation::trigger(
                'doctrine/dbal',
                'https://github.com/doctrine/dbal/pull/7658',
                'Not passing $backingIndexName to %s() is deprecated.',
                __METHOD__,
            );
        }

        if ($id !== null) {
            $this->id = $id;
        } elseif ($name !== null) {
            $this->id = $name;
        } else {
            throw new InvalidArgumentException(
                'Either the id or name must be set to a non-null value.',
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

    /** @return int|non-empty-string */
    public function getId(): int|string
    {
        return $this->id;
    }

    /** @return ?non-empty-string */
    public function getName(): ?string
    {
        return $this->name;
    }

    /** @return non-empty-string */
    public function getColumnName(): string
    {
        return $this->columnName;
    }

    public function isClustered(): bool
    {
        return $this->isClustered;
    }

    public function getOrigin(): ObjectOrigin
    {
        return $this->origin;
    }

    /** @return ?non-empty-string */
    public function getBackingIndexName(): ?string
    {
        return $this->backingIndexName;
    }
}
