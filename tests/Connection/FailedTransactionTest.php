<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Connection;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Driver\API\ExceptionConverter;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Exception\CommitFailedRollbackOnly;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\SavepointsNotSupported;
use Doctrine\DBAL\Exception\TransactionRolledBackOnDeadlock;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Throwable;
use WeakReference;

use function gc_collect_cycles;

final class FailedTransactionTest extends TestCase
{
    /** @param class-string<Throwable> $expectedException */
    #[DataProvider('exceptionProvider')]
    public function testTransactionAfterFailedBegin(Throwable $exception, string $expectedException): void
    {
        $driverConnection = self::createStub(DriverConnection::class);
        $driverConnection->method('beginTransaction')
            ->willReturnOnConsecutiveCalls(self::throwException($exception), null);
        $connection = new Connection([], $this->createDriver($driverConnection));

        $this->assertThrows($expectedException, $connection->beginTransaction(...));

        self::assertFalse($connection->isTransactionActive());

        $connection->beginTransaction();
        self::assertSame(1, $connection->getTransactionNestingLevel());
    }

    public function testFailedBeginInNoAutoCommitMode(): void
    {
        $driverConnection = self::createStub(DriverConnection::class);
        $driverConnection->method('beginTransaction')
            ->willThrowException(new LogicException());
        $connection = new Connection([], $this->createDriver($driverConnection));
        $connection->setAutoCommit(false);

        $this->assertThrows(LogicException::class, $connection->getServerVersion(...));

        self::assertTrue($connection->isTransactionActive());
    }

    public function testConnectionLossDuringBegin(): void
    {
        $driverConnection = self::createStub(DriverConnection::class);
        $driverConnection->method('beginTransaction')
            ->willThrowException($this->createConnectionLoss());
        $connection = new Connection([], $this->createDriver($driverConnection));

        $this->assertThrows(ConnectionLost::class, $connection->beginTransaction(...));

        self::assertSame(0, $connection->getTransactionNestingLevel());
    }

    public function testConnectionLossDuringSavepoint(): void
    {
        $connection = $this->createConnection('SAVEPOINT DOCTRINE_2', $this->createConnectionLoss());
        $connection->beginTransaction();

        $this->assertThrows(ConnectionLost::class, $connection->beginTransaction(...));

        $this->assertNewTransactionCanBeCommitted($connection);
    }

    /** @param Closure(Connection): void $endTransaction */
    #[DataProvider('endOfNestedTransactionProvider')]
    public function testConnectionLossAtTheEndOfNestedTransaction(string $failingSql, Closure $endTransaction): void
    {
        $connection = $this->createConnection($failingSql, $this->createConnectionLoss());
        $connection->beginTransaction();
        $connection->beginTransaction();

        $this->assertThrows(ConnectionLost::class, static function () use ($connection, $endTransaction): void {
            $endTransaction($connection);
        });

        $this->assertNewTransactionCanBeCommitted($connection);
    }

    public function testConnectionLossDuringNestedCommitInNoAutoCommitMode(): void
    {
        $connection = $this->createConnection('RELEASE SAVEPOINT DOCTRINE_2', $this->createConnectionLoss());
        $connection->setAutoCommit(false);
        $connection->beginTransaction();
        self::assertSame(2, $connection->getTransactionNestingLevel());

        $this->assertThrows(ConnectionLost::class, $connection->commit(...));

        self::assertFalse($connection->isConnected());
        self::assertSame(0, $connection->getTransactionNestingLevel());
    }

    /** @return iterable<string, array{string, Closure(Connection): void}> */
    public static function endOfNestedTransactionProvider(): iterable
    {
        yield 'commit' => [
            'RELEASE SAVEPOINT DOCTRINE_2',
            static function (Connection $connection): void {
                $connection->commit();
            },
        ];

        yield 'rollback' => [
            'ROLLBACK TO SAVEPOINT DOCTRINE_2',
            static function (Connection $connection): void {
                $connection->rollBack();
            },
        ];
    }

    /** @param class-string<Throwable> $expectedException */
    #[DataProvider('exceptionProvider')]
    public function testCommitAfterFailedSavepoint(Throwable $exception, string $expectedException): void
    {
        $connection = $this->createConnection('SAVEPOINT DOCTRINE_2', $exception);
        $connection->beginTransaction();

        $this->assertThrows($expectedException, $connection->beginTransaction(...));

        $this->expectException(CommitFailedRollbackOnly::class);
        $connection->commit();
    }

    public function testNestedCommitAfterFailedSavepoint(): void
    {
        $connection = $this->createConnection('SAVEPOINT DOCTRINE_3', new LogicException());
        $connection->beginTransaction();
        $connection->beginTransaction();

        $this->assertThrows(LogicException::class, $connection->beginTransaction(...));

        self::assertSame(2, $connection->getTransactionNestingLevel());

        $this->expectException(CommitFailedRollbackOnly::class);
        $connection->commit();
    }

    /** @param class-string<Throwable> $expectedException */
    #[DataProvider('exceptionProvider')]
    public function testCommitAfterFailedRollbackToSavepoint(Throwable $exception, string $expectedException): void
    {
        $connection = $this->createConnection('ROLLBACK TO SAVEPOINT DOCTRINE_2', $exception);
        $connection->beginTransaction();
        $connection->beginTransaction();

        $this->assertThrows($expectedException, $connection->rollBack(...));

        $this->expectException(CommitFailedRollbackOnly::class);
        $connection->commit();
    }

    /** @param class-string<Throwable> $expectedException */
    #[DataProvider('exceptionProvider')]
    public function testCommitAfterFailedReleaseOfSavepoint(Throwable $exception, string $expectedException): void
    {
        $connection = $this->createConnection('RELEASE SAVEPOINT DOCTRINE_2', $exception);
        $connection->beginTransaction();
        $connection->beginTransaction();

        $this->assertThrows($expectedException, $connection->commit(...));

        self::assertSame(1, $connection->getTransactionNestingLevel());

        $this->expectException(CommitFailedRollbackOnly::class);
        $connection->commit();
    }

    /** @return iterable<string, array{Throwable, class-string<Throwable>}> */
    public static function exceptionProvider(): iterable
    {
        yield 'driver' => [
            new class ('The database is busy.') extends AbstractException {
            },
            DriverException::class,
        ];

        yield 'middleware' => [new LogicException(), LogicException::class];
    }

    public function testCommitAfterNestedTransactionWithoutSavepointSupport(): void
    {
        $connection = $this->createConnectionWithoutSavepointSupport();
        $connection->beginTransaction();

        $this->assertThrows(SavepointsNotSupported::class, $connection->beginTransaction(...));

        $connection->commit();
        self::assertFalse($connection->isTransactionActive());
    }

    public function testRollbackOnlyTransactionWithoutSavepointSupport(): void
    {
        $connection = $this->createConnectionWithoutSavepointSupport();
        $connection->beginTransaction();
        $connection->setRollbackOnly();

        $this->assertThrows(SavepointsNotSupported::class, $connection->beginTransaction(...));

        $this->expectException(CommitFailedRollbackOnly::class);
        $connection->commit();
    }

    public function testCommitAfterFailedCustomSavepoint(): void
    {
        $connection = $this->createConnectionWithCustomSavepoints('createSavepoint');
        $connection->beginTransaction();

        $this->assertThrows(LogicException::class, $connection->beginTransaction(...));

        $this->expectException(CommitFailedRollbackOnly::class);
        $connection->commit();
    }

    public function testCommitAfterCustomReleaseOfSavepointMarkedTransaction(): void
    {
        $driver = $this->createDriver(self::createStub(DriverConnection::class));

        $connection = new class ([], $driver) extends Connection {
            public function releaseSavepoint(string $savepoint): void
            {
                $this->setRollbackOnly();
            }
        };
        $connection->beginTransaction();
        $connection->beginTransaction();
        $connection->commit();

        $this->expectException(CommitFailedRollbackOnly::class);
        $connection->commit();
    }

    public function testCommitAfterFailedRollbackOfCustomSavepoint(): void
    {
        $connection = $this->createConnectionWithCustomSavepoints('rollbackSavepoint');
        $connection->beginTransaction();
        $connection->beginTransaction();

        $this->assertThrows(LogicException::class, $connection->rollBack(...));

        $this->expectException(CommitFailedRollbackOnly::class);
        $connection->commit();
    }

    public function testConnectionLossAfterDeadlock(): void
    {
        $driverConnection = self::createStub(DriverConnection::class);
        $driverConnection->method('exec')
            ->willThrowException($this->createDeadlock());
        $driverConnection->method('rollBack')
            ->willThrowException($this->createConnectionLoss());
        $connection = new Connection([], $this->createDriver($driverConnection));
        $connection->beginTransaction();

        $this->assertThrows(ConnectionLost::class, static function () use ($connection): void {
            $connection->executeStatement('UPDATE t SET a = 1');
        });

        $this->assertNewTransactionCanBeCommitted($connection);
    }

    public function testConnectionLossAfterDeadlockWhenReplacementBegins(): void
    {
        $driverConnection = self::createStub(DriverConnection::class);
        $driverConnection->method('exec')
            ->willThrowException($this->createDeadlock());
        $driverConnection->method('beginTransaction')
            ->willReturnOnConsecutiveCalls(
                null,
                self::throwException($this->createConnectionLoss()),
                null,
            );
        $connection = new Connection([], $this->createDriver($driverConnection));
        $connection->beginTransaction();

        $this->assertThrows(ConnectionLost::class, static function () use ($connection): void {
            $connection->executeStatement('UPDATE t SET a = 1');
        });

        $this->assertNewTransactionCanBeCommitted($connection);
    }

    public function testDeadlockWhenDriverRefusesRollback(): void
    {
        $driverConnection = $this->createMock(DriverConnection::class);
        $driverConnection->method('exec')
            ->willThrowException($this->createDeadlock());
        $driverConnection->method('rollBack')
            ->willThrowException($this->createRefusalToRollBack());
        $driverConnection->expects(self::exactly(2))
            ->method('beginTransaction');
        $connection = new Connection([], $this->createDriver($driverConnection));
        $connection->beginTransaction();

        $this->assertThrows(DeadlockException::class, static function () use ($connection): void {
            $connection->executeStatement('UPDATE t SET a = 1');
        });

        $this->expectException(CommitFailedRollbackOnly::class);

        $connection->commit();
    }

    public function testDeadlockWhenReplacementCannotBegin(): void
    {
        $driverConnection = self::createStub(DriverConnection::class);
        $driverConnection->method('exec')
            ->willThrowException($this->createDeadlock());
        $driverConnection->method('beginTransaction')
            ->willReturnOnConsecutiveCalls(
                null,
                self::throwException($this->createFailureToBegin()),
            );
        $connection = new Connection([], $this->createDriver($driverConnection));
        $connection->beginTransaction();

        $this->assertThrows(DeadlockException::class, static function () use ($connection): void {
            $connection->executeStatement('UPDATE t SET a = 1');
        });

        $this->expectException(CommitFailedRollbackOnly::class);

        $connection->commit();
    }

    public function testDeadlockInTransactionalWhenReplacementCannotBegin(): void
    {
        $driverConnection = self::createStub(DriverConnection::class);
        $driverConnection->method('exec')
            ->willThrowException($this->createDeadlock());
        $driverConnection->method('beginTransaction')
            ->willReturnOnConsecutiveCalls(
                null,
                self::throwException($this->createFailureToBegin()),
            );
        $driverConnection->method('rollBack')
            ->willReturnOnConsecutiveCalls(
                null,
                self::throwException($this->createRefusalToRollBack()),
            );
        $connection = new Connection([], $this->createDriver($driverConnection));

        $this->expectException(DeadlockException::class);

        $connection->transactional(static function (Connection $connection): void {
            $connection->executeStatement('UPDATE t SET a = 1');
        });
    }

    public function testDeadlockAfterReplacementCouldNotBegin(): void
    {
        $driverConnection = self::createStub(DriverConnection::class);
        $driverConnection->method('exec')
            ->willThrowException($this->createDeadlock());
        $driverConnection->method('beginTransaction')
            ->willReturnOnConsecutiveCalls(
                null,
                self::throwException($this->createFailureToBegin()),
                null,
            );
        $driverConnection->method('rollBack')
            ->willReturnOnConsecutiveCalls(
                null,
                null,
                self::throwException($this->createFailureToRollBack()),
            );
        $connection = new Connection([], $this->createDriver($driverConnection));
        $connection->beginTransaction();

        $this->assertThrows(DeadlockException::class, static function () use ($connection): void {
            $connection->executeStatement('UPDATE t SET a = 1');
        });
        $this->assertThrows(DeadlockException::class, static function () use ($connection): void {
            $connection->executeStatement('UPDATE t SET a = 1');
        });

        $this->expectException(DriverException::class);

        $connection->rollBack();
    }

    public function testTransactionAfterReplacementCouldNotBegin(): void
    {
        $driverConnection = self::createStub(DriverConnection::class);
        $driverConnection->method('exec')
            ->willThrowException($this->createDeadlock());
        $driverConnection->method('beginTransaction')
            ->willReturnOnConsecutiveCalls(
                null,
                self::throwException($this->createFailureToBegin()),
                null,
            );
        $driverConnection->method('rollBack')
            ->willReturnOnConsecutiveCalls(
                null,
                self::throwException($this->createRefusalToRollBack()),
                self::throwException($this->createFailureToRollBack()),
            );
        $connection = new Connection([], $this->createDriver($driverConnection));
        $connection->beginTransaction();

        $this->assertThrows(DeadlockException::class, static function () use ($connection): void {
            $connection->executeStatement('UPDATE t SET a = 1');
        });

        $connection->rollBack();
        $connection->beginTransaction();

        $this->expectException(DriverException::class);

        $connection->rollBack();
    }

    public function testConnectionLossOnRollbackAfterReplacementCouldNotBegin(): void
    {
        $driverConnection = self::createStub(DriverConnection::class);
        $driverConnection->method('exec')
            ->willThrowException($this->createDeadlock());
        $driverConnection->method('beginTransaction')
            ->willReturnOnConsecutiveCalls(
                null,
                self::throwException($this->createFailureToBegin()),
                null,
            );
        $driverConnection->method('rollBack')
            ->willReturnOnConsecutiveCalls(
                null,
                self::throwException($this->createConnectionLoss()),
            );
        $connection = new Connection([], $this->createDriver($driverConnection));
        $connection->beginTransaction();

        $this->assertThrows(DeadlockException::class, static function () use ($connection): void {
            $connection->executeStatement('UPDATE t SET a = 1');
        });
        $this->assertThrows(ConnectionLost::class, $connection->rollBack(...));

        $this->assertNewTransactionCanBeCommitted($connection);
    }

    public function testNestedTransactionAfterReplacementCouldNotBegin(): void
    {
        $statements       = [];
        $driverConnection = $this->createDriverConnection('UPDATE t SET a = 1', $this->createDeadlock(), $statements);
        $driverConnection->method('beginTransaction')
            ->willReturnOnConsecutiveCalls(
                null,
                self::throwException($this->createFailureToBegin()),
            );
        $connection = new Connection([], $this->createDriver($driverConnection));
        $connection->beginTransaction();

        $this->assertThrows(DeadlockException::class, static function () use ($connection): void {
            $connection->executeStatement('UPDATE t SET a = 1');
        });

        $connection->beginTransaction();
        $connection->rollBack();

        self::assertSame(['UPDATE t SET a = 1', 'SAVEPOINT DOCTRINE_2'], $statements);
    }

    public function testDeadlockWhenMiddlewareFailsDuringReplacement(): void
    {
        $statements       = [];
        $driverConnection = $this->createDriverConnection('UPDATE t SET a = 1', $this->createDeadlock(), $statements);
        $driverConnection->method('rollBack')
            ->willReturnOnConsecutiveCalls(self::throwException(new LogicException()), null);
        $connection = new Connection([], $this->createDriver($driverConnection));
        $connection->beginTransaction();
        $connection->beginTransaction();

        $this->assertThrows(LogicException::class, static function () use ($connection): void {
            $connection->executeStatement('UPDATE t SET a = 1');
        });
        self::assertTrue($connection->isRollbackOnly());

        $connection->rollBack();
        $connection->rollBack();

        self::assertSame(['SAVEPOINT DOCTRINE_2', 'UPDATE t SET a = 1'], $statements);
    }

    public function testDeadlockOutsideOfTransaction(): void
    {
        $driverConnection = $this->createMock(DriverConnection::class);
        $driverConnection->method('exec')
            ->willThrowException($this->createDeadlock());
        $driverConnection->expects(self::never())
            ->method('rollBack');
        $driverConnection->expects(self::never())
            ->method('beginTransaction');
        $connection = new Connection([], $this->createDriver($driverConnection));

        $this->assertThrows(DeadlockException::class, static function () use ($connection): void {
            $connection->executeStatement('UPDATE t SET a = 1');
        });
    }

    public function testDeadlockOfPreparedStatement(): void
    {
        $connection = new Connection([], $this->createDriver($this->createDriverConnectionWithDeadlockingStatement()));
        $connection->beginTransaction();
        $statement = $connection->prepare('UPDATE t SET a = 1');

        $this->assertThrows(DeadlockException::class, $statement->executeStatement(...));

        $this->expectException(CommitFailedRollbackOnly::class);

        $connection->commit();
    }

    public function testDeadlockOfStatementPreparedOnPreviousConnection(): void
    {
        $previousDriverConnection = $this->createDriverConnectionWithDeadlockingStatement();
        $connection               = new Connection([], $this->createDriverConnectingTo($previousDriverConnection));

        $statement = $connection->prepare('UPDATE t SET a = 1');
        $connection->close();
        $connection->beginTransaction();

        $this->assertThrows(DeadlockException::class, $statement->executeStatement(...));

        $connection->commit();
    }

    public function testDeadlockOfStatementPreparedOnClosedConnection(): void
    {
        $driverConnection       = $this->createDriverConnectionWithDeadlockingStatement();
        $closedDriverConnection = WeakReference::create($driverConnection);
        $connection             = new Connection([], $this->createDriverConnectingTo($driverConnection));
        unset($driverConnection);

        $statement = $connection->prepare('UPDATE t SET a = 1');
        $connection->close();

        // The test double references itself through the invocations it records.
        gc_collect_cycles();
        self::assertNull($closedDriverConnection->get());

        $connection->beginTransaction();

        $this->assertThrows(DeadlockException::class, $statement->executeStatement(...));

        $connection->commit();
    }

    public function testRollbackAfterDeadlockOnSavepoint(): void
    {
        $statements       = [];
        $driverConnection = $this->createDriverConnection('SAVEPOINT DOCTRINE_3', $this->createDeadlock(), $statements);
        $connection       = new Connection([], $this->createDriver($driverConnection));
        $connection->beginTransaction();
        $connection->beginTransaction();

        $this->assertThrows(DeadlockException::class, $connection->beginTransaction(...));

        $connection->rollBack();
        $connection->rollBack();

        self::assertSame(['SAVEPOINT DOCTRINE_2', 'SAVEPOINT DOCTRINE_3'], $statements);
        self::assertFalse($connection->isTransactionActive());
    }

    public function testTransactionAfterClosingRollbackOnlyTransaction(): void
    {
        $connection = new Connection([], $this->createDriver(self::createStub(DriverConnection::class)));
        $connection->beginTransaction();
        $connection->setRollbackOnly();
        $connection->close();

        $this->assertNewTransactionCanBeCommitted($connection);
    }

    private function assertNewTransactionCanBeCommitted(Connection $connection): void
    {
        self::assertSame(0, $connection->getTransactionNestingLevel());

        $connection->beginTransaction();
        $connection->commit();
        self::assertFalse($connection->isTransactionActive());
    }

    /** @param class-string<Throwable> $expectedException */
    private function assertThrows(string $expectedException, callable $function): void
    {
        $exception = null;

        try {
            $function();
        } catch (Throwable $exception) {
        }

        self::assertInstanceOf($expectedException, $exception);
    }

    private function createConnection(string $failingSql, Throwable $exception): Connection
    {
        return new Connection([], $this->createDriver($this->createDriverConnection($failingSql, $exception)));
    }

    /**
     * Creates a driver connection that records the statements it executes and fails to execute the given one.
     *
     * @param list<string> $statements
     */
    private function createDriverConnection(
        string $failingSql,
        Throwable $exception,
        array &$statements = [],
    ): DriverConnection&Stub {
        $driverConnection = self::createStub(DriverConnection::class);
        $driverConnection->method('exec')
            ->willReturnCallback(static function (string $sql) use ($failingSql, $exception, &$statements): int {
                $statements[] = $sql;

                if ($sql === $failingSql) {
                    throw $exception;
                }

                return 0;
            });

        return $driverConnection;
    }

    /**
     * Creates a driver connection whose prepared statements fail with a deadlock.
     */
    private function createDriverConnectionWithDeadlockingStatement(): DriverConnection
    {
        $driverStatement = self::createStub(Driver\Statement::class);
        $driverStatement->method('execute')
            ->willThrowException($this->createDeadlock());

        return self::createConfiguredStub(DriverConnection::class, ['prepare' => $driverStatement]);
    }

    private function createConnectionWithCustomSavepoints(string $failingMethod): Connection
    {
        $platform = self::createConfiguredStub(AbstractPlatform::class, ['supportsSavepoints' => false]);
        $driver   = $this->createDriver(self::createStub(DriverConnection::class), $platform);

        $connection = $this->getMockBuilder(Connection::class)
            ->onlyMethods(['createSavepoint', 'rollbackSavepoint'])
            ->setConstructorArgs([[], $driver])
            ->getMock();
        $connection->expects(self::once())
            ->method($failingMethod)
            ->willThrowException(new LogicException());

        return $connection;
    }

    private function createConnectionWithoutSavepointSupport(): Connection
    {
        $platform = self::createConfiguredStub(AbstractPlatform::class, ['supportsSavepoints' => false]);

        return new Connection([], $this->createDriver(self::createStub(DriverConnection::class), $platform));
    }

    private function createDriver(DriverConnection $driverConnection, ?AbstractPlatform $platform = null): Driver
    {
        return self::createConfiguredStub(Driver::class, [
            'connect' => $driverConnection,
            'getDatabasePlatform' => $platform ?? new SQLitePlatform(),
            'getExceptionConverter' => $this->createExceptionConverter(),
        ]);
    }

    /**
     * Creates a driver that connects to the given driver connection first and to another one afterwards.
     */
    private function createDriverConnectingTo(DriverConnection $driverConnection): Driver
    {
        $driver = self::createStub(Driver::class);
        $driver->method('connect')
            ->willReturnOnConsecutiveCalls($driverConnection, self::createStub(DriverConnection::class));
        $driver->method('getDatabasePlatform')
            ->willReturn(new SQLitePlatform());
        $driver->method('getExceptionConverter')
            ->willReturn($this->createExceptionConverter());

        return $driver;
    }

    private function createExceptionConverter(): ExceptionConverter
    {
        $exceptionConverter = self::createStub(ExceptionConverter::class);
        $exceptionConverter->method('convert')
            ->willReturnCallback(static function (Driver\Exception $exception): DriverException {
                if ($exception->getSQLState() === 'lost') {
                    return new ConnectionLost($exception, null);
                }

                if ($exception->getSQLState() === 'deadlock') {
                    return new TransactionRolledBackOnDeadlock($exception, null);
                }

                return new DriverException($exception, null);
            });

        return $exceptionConverter;
    }

    private function createConnectionLoss(): AbstractException
    {
        return new class ('The connection is lost.', 'lost') extends AbstractException {
        };
    }

    private function createRefusalToRollBack(): AbstractException
    {
        return new class ('There is no active transaction.') extends AbstractException {
        };
    }

    private function createFailureToRollBack(): AbstractException
    {
        return new class ('The transaction could not be rolled back.') extends AbstractException {
        };
    }

    private function createFailureToBegin(): AbstractException
    {
        return new class ('The transaction could not be started.') extends AbstractException {
        };
    }

    private function createDeadlock(): AbstractException
    {
        return new class ('Deadlock found when trying to get lock.', 'deadlock') extends AbstractException {
        };
    }
}
