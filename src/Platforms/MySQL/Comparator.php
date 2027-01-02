<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Platforms\MySQL;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Comparator as BaseComparator;
use Doctrine\DBAL\Schema\ComparatorConfig;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;

use function array_diff_assoc;
use function array_shift;
use function in_array;

/**
 * Compares schemas in the context of MySQL platform.
 *
 * In MySQL, unless specified explicitly, the column's character set and collation are inherited from its containing
 * table. So during comparison, an omitted value and the value that matches the default value of table in the
 * desired schema must be considered equal.
 *
 * Likewise, MySQL ignores an index column length that equals the length of a CHAR, VARCHAR, BINARY or VARBINARY
 * column. So during comparison, such a length and an omitted one must be considered equal.
 *
 * @phpstan-import-type PlatformOptions from Column
 */
class Comparator extends BaseComparator
{
    /** The table whose columns the index column lengths are compared with while two tables are being compared. */
    private ?Table $newTable = null;

    /** @internal The comparator can be only instantiated by a schema manager. */
    public function __construct(
        AbstractMySQLPlatform $platform,
        private readonly CharsetMetadataProvider $charsetMetadataProvider,
        private readonly CollationMetadataProvider $collationMetadataProvider,
        private readonly DefaultTableOptions $defaultTableOptions,
        ComparatorConfig $config = new ComparatorConfig(),
    ) {
        parent::__construct($platform, $config);
    }

    public function compareTables(Table $oldTable, Table $newTable): TableDiff
    {
        $oldTable       = $this->normalizeTable($oldTable);
        $newTable       = $this->normalizeTable($newTable);
        $this->newTable = $newTable;

        try {
            return parent::compareTables($oldTable, $newTable);
        } finally {
            $this->newTable = null;
        }
    }

    /** Ignores the index column lengths that MySQL ignores, but only while {@see compareTables()} runs. */
    protected function diffIndex(Index $index1, Index $index2): bool
    {
        return parent::diffIndex(
            $this->normalizeIndexColumnLengths($index1),
            $this->normalizeIndexColumnLengths($index2),
        );
    }

    private function normalizeTable(Table $table): Table
    {
        $charset   = $table->getOption('charset');
        $collation = $table->getOption('collation');

        if ($charset === null && $collation !== null) {
            $charset = $this->collationMetadataProvider->getCollationCharset($collation);
        } elseif ($charset !== null && $collation === null) {
            $collation = $this->charsetMetadataProvider->getDefaultCharsetCollation($charset);
        } elseif ($charset === null && $collation === null) {
            $charset   = $this->defaultTableOptions->getCharset();
            $collation = $this->defaultTableOptions->getCollation();
        }

        $tableOptions = [
            'charset'   => $charset,
            'collation' => $collation,
        ];

        $table = clone $table;

        foreach ($table->getColumns() as $column) {
            $originalOptions   = $column->getPlatformOptions();
            $normalizedOptions = $this->normalizeOptions($originalOptions);

            $overrideOptions = array_diff_assoc($normalizedOptions, $tableOptions);

            if ($overrideOptions !== $originalOptions) {
                /** @phpstan-ignore argument.type */
                $column->setPlatformOptions($overrideOptions);
            }
        }

        return $table;
    }

    private function normalizeIndexColumnLengths(Index $index): Index
    {
        if ($this->newTable === null || ! $index->hasOption('lengths')) {
            return $index;
        }

        $lengths           = $index->getOption('lengths');
        $normalizedLengths = [];
        $normalized        = false;

        foreach ($index->getColumns() as $columnName) {
            $length = array_shift($lengths);

            if ($length !== null && $this->isFullColumnLength($this->newTable, $columnName, (int) $length)) {
                $length     = null;
                $normalized = true;
            }

            $normalizedLengths[] = $length;
        }

        if (! $normalized) {
            return $index;
        }

        $options            = $index->getOptions();
        $options['lengths'] = $normalizedLengths;

        return new Index(
            $index->getName(),
            $index->getColumns(),
            $index->isUnique(),
            $index->isPrimary(),
            $index->getFlags(),
            $options,
        );
    }

    private function isFullColumnLength(Table $table, string $columnName, int $length): bool
    {
        if (! $table->hasColumn($columnName)) {
            return false;
        }

        $column = $table->getColumn($columnName);

        if ($column->getColumnDefinition() !== null) {
            return false;
        }

        if ($column->getTypeName() === Types::GUID) {
            return $length === 36;
        }

        if (! in_array($column->getTypeName(), [Types::STRING, Types::ASCII_STRING, Types::BINARY], true)) {
            return false;
        }

        return $column->getLength() === $length;
    }

    /**
     * @param PlatformOptions $options
     *
     * @return PlatformOptions
     */
    private function normalizeOptions(array $options): array
    {
        if (isset($options['charset']) && ! isset($options['collation'])) {
            $options['collation'] = $this->charsetMetadataProvider->getDefaultCharsetCollation($options['charset']);
        } elseif (isset($options['collation']) && ! isset($options['charset'])) {
            $options['charset'] = $this->collationMetadataProvider->getCollationCharset($options['collation']);
        }

        return $options;
    }
}
