<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Exception;

/**
 * Exception for a deadlock or a snapshot isolation conflict after which the database has rolled back the whole
 * transaction, including its savepoints.
 */
final class DeadlockRolledBackTransaction extends DeadlockException
{
}
