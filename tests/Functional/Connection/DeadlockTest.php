<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Functional\Connection;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\CommitFailedRollbackOnly;
use Doctrine\DBAL\Exception\DeadlockException;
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

use function assert;
use function extension_loaded;

use const MYSQLI_ASYNC;

class DeadlockTest extends FunctionalTestCase
{
    private Connection $otherConnection;

    /** Whether the transactions wait for each other's locks, rather than conflicting on a write. */
    private bool $waitForLocks = false;

    protected function setUp(): void
    {
        $this->otherConnection = TestUtil::getConnection();

        $platform = $this->connection->getDatabasePlatform();

        if (
            $platform instanceof MariaDBPlatform
            && $this->connection->fetchOne("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'") !== false
        ) {
            $this->connection->executeStatement('SET SESSION innodb_snapshot_isolation = ON');
        } elseif ($platform instanceof AbstractMySQLPlatform) {
            $this->otherConnection = self::connectWithMysqli();
            $this->waitForLocks    = true;
        } elseif (! $platform instanceof PostgreSQLPlatform) {
            self::markTestSkipped('Requires a platform that reports a deadlock or a write conflict.');
        }

        $this->markConnectionNotReusable();
        $this->connection->setTransactionIsolation(TransactionIsolationLevel::REPEATABLE_READ);

        $table = Table::editor()
            ->setUnquotedName('deadlock_table')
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

        $this->connection->insert('deadlock_table', ['id' => 1, 'val' => 1]);
        $this->connection->insert('deadlock_table', ['id' => 2, 'val' => 1]);
    }

    protected function tearDown(): void
    {
        $this->otherConnection->close();
    }

    public function testDeadlockInNestedTransactional(): void
    {
        $this->expectException(DeadlockException::class);

        $this->connection->transactional(function (Connection $connection): void {
            $connection->transactional(function (): void {
                $this->updateRowWithDeadlock();
            });
        });
    }

    public function testStatementAfterDeadlockInNestedTransaction(): void
    {
        $this->connection->beginTransaction();
        $this->connection->beginTransaction();
        $this->causeDeadlock();
        $this->connection->rollBack();

        $this->connection->insert('deadlock_table', ['id' => 3, 'val' => 1]);
        $this->connection->rollBack();

        self::assertFalse($this->otherConnection->fetchOne('SELECT id FROM deadlock_table WHERE id = 3'));
    }

    public function testNestedTransactionAfterDeadlock(): void
    {
        $this->connection->beginTransaction();
        $this->connection->beginTransaction();
        $this->causeDeadlock();
        $this->connection->rollBack();

        $this->connection->beginTransaction();
        $this->connection->insert('deadlock_table', ['id' => 3, 'val' => 1]);
        $this->connection->rollBack();

        self::assertFalse($this->connection->fetchOne('SELECT id FROM deadlock_table WHERE id = 3'));
    }

    public function testTransactionAfterDeadlockInNestedTransaction(): void
    {
        $this->connection->beginTransaction();
        $this->connection->beginTransaction();
        $this->causeDeadlock();
        $this->connection->rollBack();
        $this->connection->rollBack();

        $this->connection->transactional(static function (Connection $connection): void {
            $connection->insert('deadlock_table', ['id' => 3, 'val' => 1]);
        });

        self::assertSame(3, (int) $this->otherConnection->fetchOne('SELECT id FROM deadlock_table WHERE id = 3'));
    }

    public function testCommitAfterDeadlock(): void
    {
        if (! $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::markTestSkipped('Only MySQL and MariaDB roll back the whole transaction on a deadlock.');
        }

        $this->connection->beginTransaction();
        $this->causeDeadlock();

        $this->expectException(CommitFailedRollbackOnly::class);

        $this->connection->commit();
    }

    /**
     * Updates a row in the current transaction while another transaction makes that fail with a deadlock or a write
     * conflict.
     */
    private function updateRowWithDeadlock(): void
    {
        if (! $this->waitForLocks) {
            // Updating the row that the current transaction has read in another transaction makes updating it in the
            // current transaction as well conflict.
            $this->connection->fetchOne('SELECT val FROM deadlock_table WHERE id = 1');
            $this->otherConnection->update('deadlock_table', ['val' => 2], ['id' => 1]);
            $this->connection->update('deadlock_table', ['val' => 3], ['id' => 1]);

            return;
        }

        $this->connection->update('deadlock_table', ['val' => 2], ['id' => 2]);

        // Changing more rows makes the other transaction the larger one, so that the database rolls back the current
        // one to resolve the deadlock.
        $this->otherConnection->beginTransaction();
        $this->otherConnection->update('deadlock_table', ['val' => 2], ['id' => 1]);

        for ($id = 11; $id <= 20; $id++) {
            $this->otherConnection->insert('deadlock_table', ['id' => $id, 'val' => 1]);
        }

        $mysqli = $this->otherConnection->getNativeConnection();
        assert($mysqli instanceof mysqli);
        $mysqli->query('UPDATE deadlock_table SET val = 3 WHERE id = 2', MYSQLI_ASYNC);

        try {
            $this->connection->update('deadlock_table', ['val' => 3], ['id' => 1]);
        } finally {
            $mysqli->reap_async_query();
            $this->otherConnection->rollBack();
        }
    }

    private function causeDeadlock(): void
    {
        try {
            $this->updateRowWithDeadlock();
        } catch (DeadlockException) {
            return;
        }

        self::fail('Updating the row should have caused a deadlock.');
    }

    /**
     * Connects with mysqli, which can wait for a lock without blocking the test.
     */
    private static function connectWithMysqli(): Connection
    {
        if (TestUtil::isDriverOneOf('mysqli')) {
            return TestUtil::getConnection();
        }

        if (! extension_loaded('mysqli')) {
            self::markTestSkipped('Requires the mysqli extension.');
        }

        $params = TestUtil::getConnectionParams();

        // The driver options are those of the driver under test.
        unset($params['driverOptions']);
        $params['driver'] = 'mysqli';

        return DriverManager::getConnection($params);
    }
}
