<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Exception;

use Doctrine\DBAL\ConnectionException;

final class CommitFailedAfterDeadlock extends ConnectionException implements RetryableException
{
    public static function new(DeadlockRolledBackTransaction $deadlock): self
    {
        return new self('Transaction commit failed because a deadlock has rolled back the transaction.', 0, $deadlock);
    }
}
