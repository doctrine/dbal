<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Exception;

/**
 * A deadlock or write conflict after which the database has rolled back the whole transaction, including its
 * savepoints.
 *
 * @internal
 */
final class TransactionRolledBackOnDeadlock extends DeadlockException
{
}
