<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Exception;

use Doctrine\DBAL\Exception;
use LogicException;

use function sprintf;

final class InvalidColumnDeclaration extends LogicException implements Exception
{
    public static function fromInvalidColumnType(?string $columnName, InvalidColumnType $e): self
    {
        return new self(
            sprintf('Column "%s" has invalid type', $columnName ?? '<unnamed>'),
            0,
            $e,
        );
    }

    public static function fromMissingColumnType(string $columnName): self
    {
        return new self(sprintf(
            'Column "%s" has no type. The column definition must contain a "typeName" key.',
            $columnName,
        ));
    }

    public static function fromTable(string $tableName, self $e): self
    {
        return new self(sprintf('%s (table "%s")', $e->getMessage(), $tableName), 0, $e);
    }
}
