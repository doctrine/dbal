<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Schema\Introspection;

use Doctrine\DBAL\Schema\Exception\InvalidState;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\UniqueConstraint;

use function array_filter;
use function array_values;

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
        $constraintNames = [];

        foreach ($uniqueConstraints as $uniqueConstraint) {
            try {
                $name = $uniqueConstraint->getObjectName();
            } catch (InvalidState) {
                continue;
            }

            if ($name === null) {
                continue;
            }

            $constraintNames[$name->toString()] = true;
        }

        if ($constraintNames === []) {
            return $indexes;
        }

        return array_values(array_filter(
            $indexes,
            static fn (Index $index): bool => ! isset($constraintNames[$index->getObjectName()->toString()]),
        ));
    }
}
