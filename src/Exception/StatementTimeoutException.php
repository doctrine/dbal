<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Exception;

/**
 * Exception for a statement aborted by the server because it exceeded its maximum execution time.
 */
class StatementTimeoutException extends ServerException
{
}
