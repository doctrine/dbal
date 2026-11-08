<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Schema\Metadata;

use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\ObjectOrigin;
use Doctrine\Deprecations\Deprecation;

use function func_num_args;

/**
 * A row of metadata describing an index column.
 */
final readonly class IndexColumnMetadataRow
{
    /**
     * @param ?non-empty-string    $schemaName
     * @param non-empty-string     $tableName
     * @param non-empty-string     $indexName
     * @param ?non-empty-string    $predicate
     * @param non-empty-string     $columnName
     * @param ?positive-int        $columnLength
     * @param ?non-empty-string    $method
     * @param array<string, mixed> $columnOptions Platform-specific options of the indexed column
     */
    public function __construct(
        private ?string $schemaName,
        private string $tableName,
        private string $indexName,
        private IndexType $type,
        private bool $isClustered,
        private ?string $predicate,
        private string $columnName,
        private ?int $columnLength,
        private ObjectOrigin $origin = ObjectOrigin::DECLARED,
        private ?string $method = null,
        private array $columnOptions = [],
    ) {
        if (func_num_args() < 9) {
            Deprecation::trigger(
                'doctrine/dbal',
                'https://github.com/doctrine/dbal/pull/7620',
                'Not passing $origin to %s() is deprecated.',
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

    /** @return non-empty-string */
    public function getIndexName(): string
    {
        return $this->indexName;
    }

    public function getType(): IndexType
    {
        return $this->type;
    }

    public function isClustered(): bool
    {
        return $this->isClustered;
    }

    /** @return ?non-empty-string */
    public function getPredicate(): ?string
    {
        return $this->predicate;
    }

    /** @return non-empty-string */
    public function getColumnName(): string
    {
        return $this->columnName;
    }

    /** @return ?positive-int */
    public function getColumnLength(): ?int
    {
        return $this->columnLength;
    }

    public function getOrigin(): ObjectOrigin
    {
        return $this->origin;
    }

    /** @return ?non-empty-string */
    public function getMethod(): ?string
    {
        return $this->method;
    }

    /** @return array<string, mixed> */
    public function getColumnOptions(): array
    {
        return $this->columnOptions;
    }
}
