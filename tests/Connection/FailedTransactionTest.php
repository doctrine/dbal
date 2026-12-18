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
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\SavepointsNotSupported;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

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
        $driverConnection = self::createStub(DriverConnection::class);
        $driverConnection->method('exec')
            ->willReturnCallback(static function (string $sql) use ($failingSql, $exception): int {
                if ($sql === $failingSql) {
                    throw $exception;
                }

                return 0;
            });

        return new Connection([], $this->createDriver($driverConnection));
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
        $exceptionConverter = self::createStub(ExceptionConverter::class);
        $exceptionConverter->method('convert')
            ->willReturnCallback(static function (Driver\Exception $exception): DriverException {
                if ($exception->getSQLState() === 'lost') {
                    return new ConnectionLost($exception, null);
                }

                return new DriverException($exception, null);
            });

        return self::createConfiguredStub(Driver::class, [
            'connect' => $driverConnection,
            'getDatabasePlatform' => $platform ?? new SQLitePlatform(),
            'getExceptionConverter' => $exceptionConverter,
        ]);
    }

    private function createConnectionLoss(): AbstractException
    {
        return new class ('The connection is lost.', 'lost') extends AbstractException {
        };
    }
}
