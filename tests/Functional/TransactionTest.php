<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Functional;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\Deferrability;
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

    public function testBeginTransactionAfterRefusedCommit(): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if (
            ! $platform instanceof OraclePlatform
            && ! $platform instanceof PostgreSQLPlatform
            && ! $platform instanceof SQLitePlatform
        ) {
            self::markTestSkipped('Only databases supporting deferrable constraints are eligible for this test.');
        }

        $this->dropAndCreateTable(
            Table::editor()
                ->setUnquotedName('refused_commit')
                ->setColumns(
                    Column::editor()
                        ->setUnquotedName('id')
                        ->setTypeName(Types::INTEGER)
                        ->create(),
                    Column::editor()
                        ->setUnquotedName('parent_id')
                        ->setTypeName(Types::INTEGER)
                        ->create(),
                )
                ->setPrimaryKeyConstraint(
                    PrimaryKeyConstraint::editor()
                        ->setUnquotedColumnNames('id')
                        ->create(),
                )
                ->setForeignKeyConstraints(
                    ForeignKeyConstraint::editor()
                        ->setUnquotedReferencingColumnNames('parent_id')
                        ->setUnquotedReferencedTableName('refused_commit')
                        ->setUnquotedReferencedColumnNames('id')
                        ->setDeferrability(Deferrability::DEFERRED)
                        ->create(),
                )
                ->create(),
        );

        $this->connection->beginTransaction();
        $this->connection->insert('refused_commit', ['id' => 1, 'parent_id' => 2]);

        try {
            $this->connection->commit();
            self::fail('The commit should have been refused.');
        } catch (DriverException) {
        }

        $this->connection->beginTransaction();
        $this->connection->insert('refused_commit', ['id' => 3, 'parent_id' => 3]);
        $this->connection->commit();

        self::assertEquals([3], $this->connection->fetchFirstColumn('SELECT id FROM refused_commit'));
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
