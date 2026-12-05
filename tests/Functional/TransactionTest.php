<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Functional;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Tests\FunctionalTestCase;
use Doctrine\DBAL\Tests\TestUtil;
use Doctrine\DBAL\TransactionIsolationLevel;
use Doctrine\DBAL\Types\Types;
use mysqli;
use PHPUnit\Framework\Attributes\DataProvider;

use function assert;
use function extension_loaded;
use function func_get_args;
use function restore_error_handler;
use function set_error_handler;
use function sprintf;

use const E_WARNING;
use const MYSQLI_ASYNC;

class TransactionTest extends FunctionalTestCase
{
    public function testBeginTransactionFailure(): void
    {
        $this->expectConnectionLoss(static function (Connection $connection): void {
            $connection->beginTransaction();
        });
    }

    public function testCommitFailure(): void
    {
        $this->connection->beginTransaction();

        $this->expectConnectionLoss(static function (Connection $connection): void {
            $connection->commit();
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

        $this->ignoreWarnings($scenario);
    }

    private function ignoreWarnings(callable $scenario): void
    {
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

    public function testTransactionAfterClosingRollbackOnlyTransaction(): void
    {
        $this->markConnectionNotReusable();

        $this->connection->beginTransaction();
        $this->connection->setRollbackOnly();
        $this->connection->close();

        $this->connection->beginTransaction();
        $this->connection->commit();

        self::assertFalse($this->connection->isTransactionActive());
    }

    public function testDeadlockInNestedTransaction(): void
    {
        $lockingConnection = $this->lockRowsForDeadlock();

        $this->expectException(DeadlockException::class);

        $this->deadlockInNestedTransaction($lockingConnection);
    }

    public function testStatementAfterDeadlockInNestedTransaction(): void
    {
        $lockingConnection = $this->lockRowsForDeadlock();

        $this->assertDeadlock(function () use ($lockingConnection): void {
            $this->connection->transactional(function (Connection $connection) use ($lockingConnection): void {
                try {
                    $connection->transactional(function () use ($lockingConnection): void {
                        $this->deadlock($lockingConnection);
                    });
                } finally {
                    $connection->insert('deadlock_test', ['id' => 6, 'val' => 0]);
                }
            });
        });

        self::assertSame([], $this->connection->fetchFirstColumn('SELECT id FROM deadlock_test WHERE id > 5'));
    }

    public function testRollbackAfterDeadlockAndConnectionLoss(): void
    {
        $lockingConnection = $this->lockRowsForDeadlock();

        $this->connection->beginTransaction();

        $this->assertDeadlock(function () use ($lockingConnection): void {
            $this->deadlock($lockingConnection);
        });

        $this->killCurrentSession();
        $this->ignoreWarnings(static function (Connection $connection): void {
            $connection->rollBack();
        });

        self::assertEquals(1, $this->connection->fetchOne('SELECT 1'));
    }

    public function testTransactionAfterDeadlockInNestedTransaction(): void
    {
        $lockingConnection = $this->lockRowsForDeadlock();

        $this->assertDeadlock(function () use ($lockingConnection): void {
            $this->deadlockInNestedTransaction($lockingConnection);
        });

        $this->assertNestedTransactionRollsBackToSavepoint();
    }

    public function testRollbackOnlyAfterDeadlockInNestedTransaction(): void
    {
        $lockingConnection = $this->lockRowsForDeadlock();

        $this->connection->beginTransaction();

        $this->assertDeadlock(function () use ($lockingConnection): void {
            $this->deadlockInNestedTransaction($lockingConnection);
        });

        self::assertTrue($this->connection->isRollbackOnly());
    }

    public function testRollbackOfNestedTransactionAfterDeadlock(): void
    {
        $lockingConnection = $this->lockRowsForDeadlock();

        $this->connection->beginTransaction();

        $this->assertDeadlock(function () use ($lockingConnection): void {
            $this->connection->transactional(function () use ($lockingConnection): void {
                $this->deadlock($lockingConnection);
            });
        });

        $this->connection->beginTransaction();
        $this->connection->insert('deadlock_test', ['id' => 6, 'val' => 0]);
        $this->connection->rollBack();

        self::assertSame([], $this->connection->fetchFirstColumn('SELECT id FROM deadlock_test WHERE id > 5'));
    }

    /** @param Closure(self, Connection): void $scenario */
    #[DataProvider('deadlockProvider')]
    public function testCommitAfterDeadlock(Closure $scenario): void
    {
        $lockingConnection = $this->lockRowsForDeadlock();

        $this->connection->beginTransaction();

        $scenario($this, $lockingConnection);

        try {
            $this->connection->commit();
            self::fail('The commit succeeded.');
        } catch (RetryableException $e) {
            self::assertInstanceOf(DeadlockException::class, $e->getPrevious());
        }
    }

    /** @return iterable<string, array{Closure(self, Connection): void}> */
    public static function deadlockProvider(): iterable
    {
        yield 'deadlock' => [
            static function (self $test, Connection $lockingConnection): void {
                $test->assertDeadlock(static function () use ($test, $lockingConnection): void {
                    $test->deadlock($lockingConnection);
                });
            },
        ];

        yield 'deadlock in nested transaction' => [
            static function (self $test, Connection $lockingConnection): void {
                $test->assertDeadlock(static function () use ($test, $lockingConnection): void {
                    $test->deadlockInNestedTransaction($lockingConnection);
                });
            },
        ];

        yield 'nested transaction after deadlock' => [
            static function (self $test, Connection $lockingConnection): void {
                $test->assertDeadlock(static function () use ($test, $lockingConnection): void {
                    $test->deadlockInNestedTransaction($lockingConnection);
                });

                $test->connection->beginTransaction();
            },
        ];
    }

    public function testTransactionAfterSnapshotIsolationConflictInNestedTransaction(): void
    {
        if (! $this->connection->getDatabasePlatform() instanceof MariaDBPlatform) {
            self::markTestSkipped('Restricted to MariaDB.');
        }

        if ($this->connection->fetchOne("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'") === false) {
            self::markTestSkipped('Requires a MariaDB version with innodb_snapshot_isolation.');
        }

        $this->markConnectionNotReusable();
        $this->createDeadlockTable();
        $this->connection->executeStatement('SET SESSION innodb_snapshot_isolation = ON');
        $this->connection->setTransactionIsolation(TransactionIsolationLevel::REPEATABLE_READ);

        $this->assertDeadlock(function (): void {
            $this->connection->transactional(static function (Connection $connection): void {
                $connection->transactional(static function (Connection $connection): void {
                    $connection->fetchOne('SELECT val FROM deadlock_test WHERE id = 1');
                    TestUtil::getConnection()->update('deadlock_test', ['val' => 1], ['id' => 1]);
                    $connection->update('deadlock_test', ['val' => 2], ['id' => 1]);
                });
            });
        });

        $this->assertNestedTransactionRollsBackToSavepoint();
    }

    /**
     * Returns a connection whose transaction holds the locks on all rows but the first one. It has changed more rows
     * than the transaction that deadlocks with it, so InnoDB rolls back the other transaction.
     */
    private function lockRowsForDeadlock(): Connection
    {
        if (! $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::markTestSkipped('Restricted to MySQL and MariaDB.');
        }

        if (! extension_loaded('mysqli')) {
            self::markTestSkipped('Requires the mysqli extension.');
        }

        $this->createDeadlockTable();

        $params = TestUtil::getConnectionParams();

        if (! TestUtil::isDriverOneOf('mysqli')) {
            $params = ['driver' => 'mysqli', 'driverOptions' => []] + $params;
        }

        $connection = DriverManager::getConnection($params);
        $connection->beginTransaction();
        $connection->executeStatement('UPDATE deadlock_test SET val = 1 WHERE id > 1');

        return $connection;
    }

    private function deadlockInNestedTransaction(Connection $lockingConnection): void
    {
        $this->connection->transactional(function (Connection $connection) use ($lockingConnection): void {
            $connection->transactional(function () use ($lockingConnection): void {
                $this->deadlock($lockingConnection);
            });
        });
    }

    /**
     * Runs statements that deadlock with the transaction of the given connection, and rolls that transaction back.
     */
    private function deadlock(Connection $lockingConnection): void
    {
        $nativeConnection = $lockingConnection->getNativeConnection();
        assert($nativeConnection instanceof mysqli);

        try {
            $this->connection->executeStatement('UPDATE deadlock_test SET val = 2 WHERE id = 1');
            $nativeConnection->query('UPDATE deadlock_test SET val = 1 WHERE id = 1', MYSQLI_ASYNC);

            try {
                $this->connection->executeStatement('UPDATE deadlock_test SET val = 2 WHERE id = 2');
            } finally {
                $nativeConnection->reap_async_query();
            }
        } finally {
            $lockingConnection->rollBack();
        }
    }

    /** @param Closure(): void $scenario */
    private function assertDeadlock(Closure $scenario): void
    {
        try {
            $scenario();
        } catch (DeadlockException) {
            return;
        }

        self::fail('The scenario did not deadlock.');
    }

    private function createDeadlockTable(): void
    {
        $table = Table::editor()
            ->setUnquotedName('deadlock_test')
            ->setColumns(
                Column::editor()
                    ->setUnquotedName('id')
                    ->setTypeName(Types::INTEGER)
                    ->create(),
                Column::editor()
                    ->setUnquotedName('val')
                    ->setTypeName(Types::INTEGER)
                    ->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()
                    ->setUnquotedColumnNames('id')
                    ->create(),
            )
            ->create();

        $this->dropAndCreateTable($table);

        $this->connection->executeStatement(
            'INSERT INTO deadlock_test (id, val) VALUES (1, 0), (2, 0), (3, 0), (4, 0), (5, 0)',
        );
    }

    private function assertNestedTransactionRollsBackToSavepoint(): void
    {
        $this->connection->beginTransaction();
        $this->connection->insert('deadlock_test', ['id' => 6, 'val' => 0]);
        $this->connection->beginTransaction();
        $this->connection->insert('deadlock_test', ['id' => 7, 'val' => 0]);
        $this->connection->rollBack();
        $this->connection->commit();

        self::assertEquals([6], $this->connection->fetchFirstColumn('SELECT id FROM deadlock_test WHERE id > 5'));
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
