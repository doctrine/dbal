<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Functional;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\CommitFailedRollbackOnly;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\SavepointsNotSupported;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Tests\FunctionalTestCase;
use Doctrine\DBAL\Tests\TestUtil;
use Doctrine\DBAL\Types\Types;

use function func_get_args;
use function restore_error_handler;
use function set_error_handler;
use function sprintf;

use const E_WARNING;

class TransactionTest extends FunctionalTestCase
{
    public function testBeginTransactionFailure(): void
    {
        $this->expectConnectionLoss(static function (Connection $connection): void {
            try {
                $connection->beginTransaction();
            } finally {
                self::assertSame(0, $connection->getTransactionNestingLevel());
            }
        });
    }

    public function testCommitFailure(): void
    {
        $this->connection->beginTransaction();

        $this->expectConnectionLoss(static function (Connection $connection): void {
            try {
                $connection->commit();
            } finally {
                self::assertSame(0, $connection->getTransactionNestingLevel());
            }
        });
    }

    public function testRollbackFailure(): void
    {
        $this->connection->beginTransaction();

        $this->expectConnectionLoss(static function (Connection $connection): void {
            $connection->rollBack();
        });
    }

    public function testTransactionalFailureDuringCallback(): void
    {
        $this->connection->transactional(
            function (): void {
                $this->expectConnectionLoss(static function (Connection $connection): void {
                    $connection->executeQuery($connection->getDatabasePlatform()->getDummySelectSQL());
                });
            },
        );
    }

    public function testTransactionalFailureDuringCommit(): void
    {
        $this->connection->transactional(
            function (): void {
                $this->expectConnectionLoss(static function (Connection $connection): void {
                });
            },
        );
    }

    private function expectConnectionLoss(callable $scenario): void
    {
        $this->killCurrentSession();
        $this->expectException(ConnectionLost::class);

        // prevent the PHPUnit error handler from handling the "MySQL server has gone away" warning
        /** @var callable|null $previous */
        $previous = null;
        $previous = set_error_handler(static function (int $errno) use (&$previous): bool {
            if (($errno & ~E_WARNING) === 0) {
                return true;
            }

            return $previous !== null && $previous(...func_get_args());
        });
        try {
            $scenario($this->connection);
        } finally {
            restore_error_handler();
        }
    }

    private function killCurrentSession(): void
    {
        $this->markConnectionNotReusable();

        $databasePlatform = $this->connection->getDatabasePlatform();

        [$currentProcessQuery, $killProcessStatement] = match (true) {
            $databasePlatform instanceof AbstractMySQLPlatform => [
                'SELECT CONNECTION_ID()',
                'KILL %d',
            ],
            $databasePlatform instanceof PostgreSQLPlatform => [
                'SELECT pg_backend_pid()',
                'SELECT pg_terminate_backend(%d)',
            ],
            default => self::markTestSkipped('Unsupported test platform.'),
        };

        $killProcessStatement = sprintf(
            $killProcessStatement,
            (int) $this->connection->executeQuery($currentProcessQuery)->fetchOne(),
        );

        $privilegedConnection = TestUtil::getPrivilegedConnection();
        $privilegedConnection->executeStatement($killProcessStatement);
    }

    public function testTransactionAfterFailedSavepoint(): void
    {
        $this->failToCreateSavepoint();

        self::assertSame(1, $this->connection->getTransactionNestingLevel());
        $this->connection->rollBack();
        self::assertEquals(1, $this->connection->fetchOne('SELECT 1'));
    }

    public function testCommitAfterFailedSavepoint(): void
    {
        $this->failToCreateSavepoint();

        $this->expectException(CommitFailedRollbackOnly::class);
        $this->connection->commit();
    }

    public function testCommitAfterFailedSavepointOfRolledBackTransaction(): void
    {
        $this->failToCreateSavepoint(2);
        $this->connection->rollBack();

        $this->expectException(CommitFailedRollbackOnly::class);
        $this->connection->commit();
    }

    private function failToCreateSavepoint(int $enclosingTransactions = 1): void
    {
        if (! $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('Only PostgreSQL refuses a savepoint after a failed statement.');
        }

        for ($i = 0; $i < $enclosingTransactions; $i++) {
            $this->connection->beginTransaction();
        }

        try {
            $this->connection->executeStatement('INSERT INTO missing_table VALUES (1)');
            self::fail('The statement should fail');
        } catch (TableNotFoundException) {
        }

        try {
            $this->connection->beginTransaction();
            self::fail('The nested transaction should not start');
        } catch (DriverException) {
        }
    }

    public function testTransactionWithoutSavepointSupport(): void
    {
        if ($this->connection->getDatabasePlatform()->supportsSavepoints()) {
            self::markTestSkipped('The platform supports savepoints.');
        }

        $this->connection->beginTransaction();

        try {
            $this->connection->beginTransaction();
            self::fail('The nested transaction should not start');
        } catch (SavepointsNotSupported) {
        }

        $this->connection->commit();
        self::assertFalse($this->connection->isTransactionActive());
    }

    public function testNestedTransactionAfterConnectionLoss(): void
    {
        $this->connection->beginTransaction();

        $this->expectConnectionLoss(static function (Connection $connection): void {
            try {
                $connection->beginTransaction();
            } finally {
                self::assertSame(0, $connection->getTransactionNestingLevel());
            }
        });
    }

    public function testCommitAfterFailedReleaseOfSavepoint(): void
    {
        if (! $this->connection->getDatabasePlatform()->supportsReleaseSavepoints()) {
            self::markTestSkipped('The platform does not support releasing savepoints.');
        }

        $this->beginNestedTransactionWithMissingSavepoint();

        try {
            $this->connection->commit();
            self::fail('The commit should fail');
        } catch (DriverException) {
        }

        $this->expectException(CommitFailedRollbackOnly::class);
        $this->connection->commit();
    }

    public function testCommitAfterFailedRollbackToSavepoint(): void
    {
        $this->rollBackToMissingSavepoint();

        $this->expectException(CommitFailedRollbackOnly::class);
        $this->connection->commit();
    }

    public function testTransactionAfterFailedRollbackToSavepoint(): void
    {
        $this->rollBackToMissingSavepoint();

        $this->connection->rollBack();
        self::assertFalse($this->connection->isTransactionActive());

        $this->connection->beginTransaction();
        self::assertSame(1, $this->connection->getTransactionNestingLevel());
        self::assertFalse($this->connection->isRollbackOnly());
    }

    public function testEnclosingTransactionAfterFailedRollbackToSavepoint(): void
    {
        $this->rollBackToMissingSavepoint(2);

        self::assertSame(2, $this->connection->getTransactionNestingLevel());
        $this->connection->rollBack();
        self::assertSame(1, $this->connection->getTransactionNestingLevel());

        $this->expectException(CommitFailedRollbackOnly::class);
        $this->connection->commit();
    }

    public function testTransactionAfterConnectionLossInNestedCommit(): void
    {
        if (! $this->connection->getDatabasePlatform()->supportsReleaseSavepoints()) {
            self::markTestSkipped('The platform does not support releasing savepoints.');
        }

        $this->connection->beginTransaction();
        $this->connection->beginTransaction();
        $this->killCurrentSession();

        try {
            @$this->connection->commit();
            self::fail('The commit should fail');
        } catch (ConnectionLost) {
        }

        $this->connection->beginTransaction();
        self::assertFalse($this->connection->isRollbackOnly());
    }

    public function testNestedRollbackFailure(): void
    {
        if (! $this->connection->getDatabasePlatform()->supportsSavepoints()) {
            self::markTestSkipped('The platform does not support savepoints.');
        }

        $this->connection->beginTransaction();
        $this->connection->beginTransaction();

        $this->expectConnectionLoss(static function (Connection $connection): void {
            try {
                $connection->rollBack();
            } finally {
                self::assertSame(0, $connection->getTransactionNestingLevel());
            }
        });
    }

    private function rollBackToMissingSavepoint(int $enclosingTransactions = 1): void
    {
        $this->beginNestedTransactionWithMissingSavepoint($enclosingTransactions);

        try {
            $this->connection->rollBack();
            self::fail('The rollback should fail');
        } catch (DriverException) {
        }
    }

    private function beginNestedTransactionWithMissingSavepoint(int $enclosingTransactions = 1): void
    {
        if (! $this->connection->getDatabasePlatform()->supportsSavepoints()) {
            self::markTestSkipped('The platform does not support savepoints.');
        }

        $this->markConnectionNotReusable();

        for ($i = 0; $i < $enclosingTransactions; $i++) {
            $this->connection->beginTransaction();
        }

        $this->connection->createSavepoint('before_nested_transaction');
        $this->connection->beginTransaction();
        $this->connection->rollbackSavepoint('before_nested_transaction');
    }

    public function testNestedTransactionWalkthrough(): void
    {
        if (! $this->connection->getDatabasePlatform()->supportsSavepoints()) {
            self::markTestIncomplete('Broken when savepoints are not supported.');
        }

        $table = Table::editor()
            ->setUnquotedName('storage')
            ->setColumns(
                Column::editor()
                    ->setUnquotedName('test_int')
                    ->setTypeName(Types::INTEGER)
                    ->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()
                    ->setUnquotedColumnNames('test_int')
                    ->create(),
            )
            ->create();

        $this->dropAndCreateTable($table);

        $query = 'SELECT count(test_int) FROM storage';

        self::assertSame('0', (string) $this->connection->fetchOne($query));

        $result = $this->connection->transactional(
            static fn (Connection $connection) => $connection->transactional(
                static function (Connection $connection) use ($query) {
                    $connection->insert('storage', ['test_int' => 1]);

                    return $connection->fetchOne($query);
                },
            ),
        );

        self::assertSame('1', (string) $result);
        self::assertSame('1', (string) $this->connection->fetchOne($query));
    }
}
