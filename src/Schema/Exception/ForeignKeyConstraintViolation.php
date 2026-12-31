<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Schema\Exception;

use Doctrine\DBAL\Schema\SchemaException;
use RuntimeException;

use function sprintf;

/** @internal */
final class ForeignKeyConstraintViolation extends RuntimeException implements SchemaException
{
    public static function duringTableRebuild(string $table, string $parent): self
    {
        return new self(sprintf(
            'Foreign key constraint violation detected on table "%s" referencing "%s" after table rebuild.',
            $table,
            $parent,
        ));
    }
}
