<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Types\Exception;

use Exception;
use Throwable;
use function sprintf;

final class UnknownColumnType extends Exception implements TypesException
{
    private const HELP_MESSAGE = <<<TEXT
Register it in the TypeProvider of the connection, which is configured with Configuration::setTypeProvider() and does not see types registered globally.
If this error occurs during database introspection then you might have forgotten to register all database types for a Doctrine Type. Use AbstractPlatform::registerDoctrineTypeMapping() or have your custom types implement Type::getMappedDatabaseTypes(). If the type name is empty you might have a problem with the cache or forgot some mapping information.
TEXT;

    private string $requestedType;

    public static function new(string $name, Throwable|null $previous = null): self
    {
        return new self( $name, null, 0, $previous);
    }

    public static function newWithTableName(string $name, string $tableName, ?Throwable $previous = null): self
    {
        return new self($name, $tableName, 0, $previous);
    }

    private function __construct(string $name, ?string $tableName, int $code, ?Throwable $previous)
    {
        $this->requestedType = $name;

        if ($tableName !== null) {
            $message = sprintf(
                'Unknown column type "%s" requested for table "%s". '.self::HELP_MESSAGE,
                $name,
                $tableName,
            );
        } else {
            $message = sprintf('Unknown column type "%s" requested. '.self::HELP_MESSAGE, $name);
        }

        parent::__construct($message. self::HELP_MESSAGE, $code, $previous);
    }

    public function getRequestedType(): string
    {
        return $this->requestedType;
    }
}
