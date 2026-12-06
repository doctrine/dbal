<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Schema\Introspection;

use Doctrine\DBAL\Schema\Exception\InvalidState;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\UniqueConstraint;

use function array_values;
use function count;
use function strtolower;

/**
 * Filters indexes that represent unique constraints in a complete table definition.
 *
 * @internal Should be used only when assembling introspected tables.
 */
final class UniqueConstraintIndexFilter
{
    private function __construct()
    {
    }

    /**
     * @param list<Index>            $indexes
     * @param list<UniqueConstraint> $uniqueConstraints
     *
     * @return list<Index>
     */
    public static function filter(array $indexes, array $uniqueConstraints): array
    {
        foreach ($uniqueConstraints as $uniqueConstraint) {
            foreach ($indexes as $indexKey => $index) {
                if (! self::representsUniqueConstraint($index, $uniqueConstraint)) {
                    continue;
                }

                unset($indexes[$indexKey]);
            }
        }

        return array_values($indexes);
    }

    /**
     * Returns whether the index has the same name and columns as the unique constraint.
     *
     * @internal
     */
    public static function representsUniqueConstraint(Index $index, UniqueConstraint $uniqueConstraint): bool
    {
        try {
            $constraintName = $uniqueConstraint->getObjectName();

            if ($constraintName === null) {
                return false;
            }

            if ($constraintName->toString() !== $index->getObjectName()->toString()) {
                return false;
            }

            if ($index->getType() !== IndexType::UNIQUE) {
                return false;
            }

            $constraintColumns = $uniqueConstraint->getColumnNames();
            $indexedColumns    = $index->getIndexedColumns();
        } catch (InvalidState) {
            return false;
        }

        if (count($constraintColumns) !== count($indexedColumns)) {
            return false;
        }

        foreach ($constraintColumns as $position => $constraintColumn) {
            $indexedColumnName = $indexedColumns[$position]->getColumnName();

            if (strtolower($constraintColumn->toString()) !== strtolower($indexedColumnName->toString())) {
                return false;
            }
        }

        return true;
    }
}
