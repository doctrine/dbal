<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests;

use BadMethodCallException;
use Closure;
use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ConnectionException;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\API\ExceptionConverter;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\CommitFailedAfterDeadlock;
use Doctrine\DBAL\Exception\DeadlockRolledBackTransaction;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Query;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\SchemaManagerFactory;
use Doctrine\DBAL\Schema\SQLiteSchemaManager;
use Doctrine\DBAL\ServerVersionProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;
use Throwable;
use WeakReference;

use function array_shift;
use function gc_collect_cycles;

/**
 * @phpstan-import-type Params from DriverManager
 * @phpstan-import-type WrapperParameterTypeArray from Connection
 */
#[RequiresPhpExtension('pdo_mysql')]
class ConnectionTest extends TestCase
{
    private Connection $connection;

    private const CONNECTION_PARAMS = [
        'driver' => 'pdo_mysql',
        'host' => 'localhost',
        'user' => 'root',
        'password' => 'password',
        'port' => 1234,
    ];

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(self::CONNECTION_PARAMS);
    }

    private function getExecuteStatementMockConnection(): Connection&MockObject
    {
        $driver = self::createStub(Driver::class);

        return $this->getMockBuilder(Connection::class)
            ->onlyMethods(['executeStatement'])
            ->setConstructorArgs([[], $driver])
            ->getMock();
    }

    public function testIsConnected(): void
    {
        self::assertFalse($this->connection->isConnected());
    }

    public function testNoTransactionActiveByDefault(): void
    {
        self::assertFalse($this->connection->isTransactionActive());
    }

    public function testCommitWithNoActiveTransactionThrowsException(): void
    {
        $this->expectException(ConnectionException::class);
        $this->connection->commit();
    }

    public function testRollbackWithNoActiveTransactionThrowsException(): void
    {
        $this->expectException(ConnectionException::class);
        $this->connection->rollBack();
    }

    public function testSetRollbackOnlyNoActiveTransactionThrowsException(): void
    {
        $this->expectException(ConnectionException::class);
        $this->connection->setRollbackOnly();
    }

    public function testIsRollbackOnlyNoActiveTransactionThrowsException(): void
    {
        $this->expectException(ConnectionException::class);
        $this->connection->isRollbackOnly();
    }

    public function testGetDriver(): void
    {
        self::assertInstanceOf(Driver\PDO\MySQL\Driver::class, $this->connection->getDriver());
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    #[DataProvider('getQueryMethods')]
    public function testDriverExceptionIsWrapped(callable $callback): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage(
            'An exception occurred while executing a query: SQLSTATE[HY000]: General error: 1 near "MUUHAAAAHAAAA"',
        );

        $connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);

        $callback($connection, 'MUUHAAAAHAAAA');
    }

    /** @return iterable<string, array<int, callable>> */
    public static function getQueryMethods(): iterable
    {
        yield 'executeQuery' => [
            static function (Connection $connection, string $statement): void {
                $connection->executeQuery($statement);
            },
        ];

        yield 'executeStatement' => [
            static function (Connection $connection, string $statement): void {
                $connection->executeStatement($statement);
            },
        ];

        yield 'prepare' => [
            static function (Connection $connection, string $statement): void {
                $connection->prepare($statement);
            },
        ];
    }

    public function testIsAutoCommit(): void
    {
        self::assertTrue($this->connection->isAutoCommit());
    }

    public function testSetAutoCommit(): void
    {
        $this->connection->setAutoCommit(false);
        self::assertFalse($this->connection->isAutoCommit());
    }

    public function testConnectStartsTransactionInNoAutoCommitMode(): void
    {
        $driver = self::createStub(Driver::class);

        $conn = new Connection([], $driver);

        $conn->setAutoCommit(false);

        self::assertFalse($conn->isTransactionActive());

        $conn->executeQuery('SELECT 1');

        self::assertTrue($conn->isTransactionActive());
    }

    public function testTransactionIsNotActiveAfterTransactionalInAutoCommitMode(): void
    {
        $driverMock = self::createStub(Driver::class);
        $driverMock
            ->method('connect')
            ->willReturn(
                self::createStub(DriverConnection::class),
            );

        $conn = new Connection([], $driverMock);

        $conn->setAutoCommit(true);

        self::assertFalse($conn->isTransactionActive());

        $conn->transactional(static function (Connection $connection): void {
        });

        self::assertFalse($conn->isTransactionActive());
    }

    public function testTransactionIsActiveAfterTransactionalInNoAutoCommitMode(): void
    {
        $platformMock = self::createStub(AbstractPlatform::class);
        $platformMock
            ->method('supportsSavepoints')
            ->willReturn(true);

        $driverMock = self::createStub(Driver::class);
        $driverMock
            ->method('connect')
            ->willReturn(
                self::createStub(DriverConnection::class),
            );

        $driverMock
            ->method('getDatabasePlatform')
            ->willReturn(
                $platformMock,
            );

        $conn = new Connection([], $driverMock);

        $conn->setAutoCommit(false);

        $conn->transactional(static function (Connection $connection): void {
        });

        self::assertTrue($conn->isTransactionActive());
    }

    public function testCommitStartsTransactionInNoAutoCommitMode(): void
    {
        $driver = self::createStub(Driver::class);

        $conn = new Connection([], $driver);

        $conn->setAutoCommit(false);
        $conn->executeQuery('SELECT 1');
        $conn->commit();

        self::assertTrue($conn->isTransactionActive());
    }

    public function testBeginTransactionFailureAfterCommitInNoAutoCommitMode(): void
    {
        $driverConnectionMock = $this->createMock(DriverConnection::class);
        $driverConnectionMock->expects(self::exactly(2))
            ->method('beginTransaction')
            ->willReturnOnConsecutiveCalls(
                true,
                self::throwException(new RuntimeException()),
            );

        $driver = self::createStub(Driver::class);
        $driver
            ->method('connect')
            ->willReturn(
                $driverConnectionMock,
            );
        $conn = new Connection([], $driver);

        $conn->setAutoCommit(false);

        /** Invoke protected {@see Connection::connect()} */
        $conn->getServerVersion();
        try {
            $conn->commit();
        } catch (RuntimeException) {
        }

        self::assertTrue($conn->isTransactionActive());
    }

    /** @return bool[][] */
    public static function resultProvider(): array
    {
        return [[true], [false]];
    }

    public function testRollBackStartsTransactionInNoAutoCommitMode(): void
    {
        $driver = self::createStub(Driver::class);

        $conn = new Connection([], $driver);

        $conn->setAutoCommit(false);
        $conn->executeQuery('SELECT 1');
        $conn->rollBack();

        self::assertTrue($conn->isTransactionActive());
    }

    public function testSwitchingAutoCommitModeCommitsAllCurrentTransactions(): void
    {
        $platform = self::createStub(AbstractPlatform::class);
        $platform
            ->method('supportsSavepoints')
            ->willReturn(true);

        $driver = self::createStub(Driver::class);
        $driver
            ->method('getDatabasePlatform')
            ->willReturn($platform);

        $conn = new Connection([], $driver);

        $conn->beginTransaction();
        $conn->beginTransaction();
        $conn->setAutoCommit(false);

        self::assertSame(1, $conn->getTransactionNestingLevel());

        $conn->beginTransaction();
        $conn->beginTransaction();
        $conn->setAutoCommit(true);

        self::assertFalse($conn->isTransactionActive());
    }

    public function testEmptyInsert(): void
    {
        $conn = $this->getExecuteStatementMockConnection();

        $conn->expects(self::once())
            ->method('executeStatement')
            ->with('INSERT INTO footable () VALUES ()');

        $conn->insert('footable', []);
    }

    public function testUpdateWithDifferentColumnsInDataAndIdentifiers(): void
    {
        $conn = $this->getExecuteStatementMockConnection();

        $conn->expects(self::once())
            ->method('executeStatement')
            ->with(
                'UPDATE TestTable SET text = ?, is_edited = ? WHERE id = ? AND name = ?',
                [
                    'some text',
                    true,
                    1,
                    'foo',
                ],
                [
                    'string',
                    'boolean',
                    'integer',
                    'string',
                ],
            );

        $conn->update(
            'TestTable',
            [
                'text' => 'some text',
                'is_edited' => true,
            ],
            [
                'id' => 1,
                'name' => 'foo',
            ],
            [
                'text' => 'string',
                'is_edited' => 'boolean',
                'id' => 'integer',
                'name' => 'string',
            ],
        );
    }

    public function testUpdateWithSameColumnInDataAndIdentifiers(): void
    {
        $conn = $this->getExecuteStatementMockConnection();

        $conn->expects(self::once())
            ->method('executeStatement')
            ->with(
                'UPDATE TestTable SET text = ?, is_edited = ? WHERE id = ? AND is_edited = ?',
                [
                    'some text',
                    true,
                    1,
                    false,
                ],
                [
                    'string',
                    'boolean',
                    'integer',
                    'boolean',
                ],
            );

        $conn->update(
            'TestTable',
            [
                'text' => 'some text',
                'is_edited' => true,
            ],
            [
                'id' => 1,
                'is_edited' => false,
            ],
            [
                'text' => 'string',
                'is_edited' => 'boolean',
                'id' => 'integer',
            ],
        );
    }

    public function testUpdateWithIsNull(): void
    {
        $conn = $this->getExecuteStatementMockConnection();

        $conn->expects(self::once())
            ->method('executeStatement')
            ->with(
                'UPDATE TestTable SET text = ?, is_edited = ? WHERE id IS NULL AND name = ?',
                [
                    'some text',
                    null,
                    'foo',
                ],
                [
                    'string',
                    'boolean',
                    'string',
                ],
            );

        $conn->update(
            'TestTable',
            [
                'text' => 'some text',
                'is_edited' => null,
            ],
            [
                'id' => null,
                'name' => 'foo',
            ],
            [
                'text' => 'string',
                'is_edited' => 'boolean',
                'id' => 'integer',
                'name' => 'string',
            ],
        );
    }

    public function testDeleteWithIsNull(): void
    {
        $conn = $this->getExecuteStatementMockConnection();

        $conn->expects(self::once())
            ->method('executeStatement')
            ->with(
                'DELETE FROM TestTable WHERE id IS NULL AND name = ?',
                ['foo'],
                ['string'],
            );

        $conn->delete(
            'TestTable',
            [
                'id' => null,
                'name' => 'foo',
            ],
            [
                'id' => 'integer',
                'name' => 'string',
            ],
        );
    }

    /** @param non-empty-string $method */
    #[DataProvider('fetchModeProvider')]
    public function testFetch(string $method, callable $invoke, mixed $expected): void
    {
        $query  = 'SELECT * FROM foo WHERE bar = ?';
        $params = [666];
        $types  = [ParameterType::INTEGER];

        $result = $this->createMock(Result::class);
        $result->expects(self::once())
            ->method($method)
            ->willReturn($expected);

        $driver = self::createConfiguredStub(Driver::class, [
            'connect' => self::createStub(DriverConnection::class),
        ]);

        $conn = $this->getMockBuilder(Connection::class)
            ->onlyMethods(['executeQuery'])
            ->setConstructorArgs([[], $driver])
            ->getMock();

        $conn->expects(self::once())
            ->method('executeQuery')
            ->with($query, $params, $types)
            ->willReturn($result);

        self::assertSame($expected, $invoke($conn, $query, $params, $types));
    }

    /** @return iterable<string, array{
     *     non-empty-string,
     *     callable(Connection, string, list<mixed>|array<string, mixed>, WrapperParameterTypeArray): mixed,
     *     mixed,
     * }> */
    public static function fetchModeProvider(): iterable
    {
        yield 'numeric' => [
            'fetchNumeric',
            static function (Connection $connection, string $query, array $params, array $types) {
                return $connection->fetchNumeric($query, $params, $types);
            },
            ['bar'],
        ];

        yield 'associative' => [
            'fetchAssociative',
            static function (Connection $connection, string $query, array $params, array $types) {
                return $connection->fetchAssociative($query, $params, $types);
            },
            ['foo' => 'bar'],
        ];

        yield 'one' => [
            'fetchOne',
            static function (Connection $connection, string $query, array $params, array $types) {
                return $connection->fetchOne($query, $params, $types);
            },
            'bar',
        ];

        yield 'all-numeric' => [
            'fetchAllNumeric',
            static function (Connection $connection, string $query, array $params, array $types): array {
                return $connection->fetchAllNumeric($query, $params, $types);
            },
            [
                ['bar'],
                ['baz'],
            ],
        ];

        yield 'all-associative' => [
            'fetchAllAssociative',
            static function (Connection $connection, string $query, array $params, array $types): array {
                return $connection->fetchAllAssociative($query, $params, $types);
            },
            [
                ['foo' => 'bar'],
                ['foo' => 'baz'],
            ],
        ];

        yield 'first-column' => [
            'fetchFirstColumn',
            static function (Connection $connection, string $query, array $params, array $types): array {
                return $connection->fetchFirstColumn($query, $params, $types);
            },
            [
                'bar',
                'baz',
            ],
        ];
    }

    public function testCallConnectOnce(): void
    {
        $driver = $this->createMock(Driver::class);
        $driver->expects(self::once())
            ->method('connect');

        $conn = new Connection([], $driver);
        $conn->executeQuery('SELECT 1');
        $conn->executeQuery('SELECT 2');
    }

    public function testPlatformDetectionTriggersConnectionIfRequiredByTheDriver(): void
    {
        $driverConnection = $this->createMock(DriverConnection::class);
        $driverConnection->expects(self::once())
            ->method('getServerVersion')
            ->willReturn('6.6.6');

        $platform = self::createStub(AbstractPlatform::class);

        $driver = $this->createMock(Driver::class);
        $driver->expects(self::once())
            ->method('connect')
            ->willReturn($driverConnection);
        $driver->expects(self::once())
            ->method('getDatabasePlatform')
            ->willReturnCallback(static function (ServerVersionProvider $versionProvider) use ($platform) {
                self::assertSame('6.6.6', $versionProvider->getServerVersion());

                return $platform;
            });

        $connection = new Connection([], $driver);

        self::assertSame($platform, $connection->getDatabasePlatform());
    }

    public function testPlatformDetectionDoesNotTriggerConnectionIfNotRequiredByTheDriver(): void
    {
        $driverConnection = $this->createMock(DriverConnection::class);
        $driverConnection->expects(self::never())
            ->method('getServerVersion');

        $platform = self::createStub(AbstractPlatform::class);

        $driver = $this->createMock(Driver::class);
        $driver->expects(self::never())
            ->method('connect');
        $driver->expects(self::once())
            ->method('getDatabasePlatform')
            ->willReturn($platform);

        $connection = new Connection([], $driver);

        self::assertSame($platform, $connection->getDatabasePlatform());
    }

    public function testPlatformDetectionFetchedFromParameters(): void
    {
        $driverMock = $this->createMock(Driver::class);

        $driverConnectionMock = self::createStub(Driver\Connection::class);

        $platformMock = self::createStub(AbstractPlatform::class);

        $connection = new Connection(['serverVersion' => '8.0'], $driverMock);

        $driverMock->expects(self::never())
            ->method('connect')
            ->willReturn($driverConnectionMock);

        $driverMock->expects(self::once())
            ->method('getDatabasePlatform')
            ->with(new Connection\StaticServerVersionProvider('8.0'))
            ->willReturn($platformMock);

        self::assertSame($platformMock, $connection->getDatabasePlatform());
    }

    public function testPlatformDetectionFetchedFromPrimaryReplicaParameters(): void
    {
        $driverMock = $this->createMock(Driver::class);

        $driverConnectionMock = self::createStub(Driver\Connection::class);

        $platformMock = self::createStub(AbstractPlatform::class);

        $connection = new Connection(['primary' => ['serverVersion' => '8.0']], $driverMock);

        $driverMock->expects(self::never())
            ->method('connect')
            ->willReturn($driverConnectionMock);

        $driverMock->expects(self::once())
            ->method('getDatabasePlatform')
            ->with(new Connection\StaticServerVersionProvider('8.0'))
            ->willReturn($platformMock);

        self::assertSame($platformMock, $connection->getDatabasePlatform());
    }

    public function testConnectionParamsArePassedToTheQueryCacheProfileInExecuteCacheQuery(): void
    {
        $cacheItemMock = self::createStub(CacheItemInterface::class);
        $cacheItemMock->method('isHit')->willReturn(true);
        $cacheItemMock->method('get')->willReturn(['realKey' => [[], []]]);

        $resultCacheMock = $this->createMock(CacheItemPoolInterface::class);

        $resultCacheMock
            ->expects(self::atLeastOnce())
            ->method('getItem')
            ->with('cacheKey')
            ->willReturn($cacheItemMock);

        $query  = 'SELECT * FROM foo WHERE bar = ?';
        $params = [666];
        $types  = [ParameterType::INTEGER];

        $queryCacheProfileMock = $this->createMock(QueryCacheProfile::class);

        $queryCacheProfileMock
            ->method('getResultCache')
            ->willReturn($resultCacheMock);

        $expectedConnectionParams = self::CONNECTION_PARAMS;
        unset($expectedConnectionParams['password']);

        // This is our main expectation
        $queryCacheProfileMock
            ->expects(self::once())
            ->method('generateCacheKeys')
            ->with($query, $params, $types, $expectedConnectionParams)
            ->willReturn(['cacheKey', 'realKey']);

        $driver = self::createStub(Driver::class);

        (new Connection(self::CONNECTION_PARAMS, $driver))
            ->executeCacheQuery($query, $params, $types, $queryCacheProfileMock);
    }

    public function testCustomSchemaManagerFactory(): void
    {
        $schemaManager = self::createStub(AbstractSchemaManager::class);
        $factory       = $this->createMock(SchemaManagerFactory::class);
        $factory->expects(self::once())->method('createSchemaManager')->willReturn($schemaManager);

        $configuration = new Configuration();
        $configuration->setSchemaManagerFactory($factory);

        $connection = DriverManager::getConnection(['driver' => 'sqlite3', 'memory' => true], $configuration);
        self::assertSame($schemaManager, $connection->createSchemaManager());
    }

    public function testDefaultSchemaManagerFactory(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'sqlite3', 'memory' => true]);
        self::assertInstanceOf(SQLiteSchemaManager::class, $connection->createSchemaManager());
    }

    public function testItPreservesTheOriginalExceptionOnRollbackFailure(): void
    {
        $connection = new class (['memory' => true], new Driver\SQLite3\Driver()) extends Connection {
            public function rollBack(): void
            {
                throw new ConnectionException('Rollback exception');
            }
        };

        try {
            $connection->transactional(static function (): void {
                throw new ConnectionException('Original exception');
            });
            self::fail('Exception expected'); // @phpstan-ignore deadCode.unreachable
        } catch (ConnectionException $e) {
            self::assertSame('Rollback exception', $e->getMessage());
            self::assertNotNull($e->getPrevious());
            self::assertSame('Original exception', $e->getPrevious()->getMessage());
        }
    }

    /**
     * We are not sure if this can happen in real life scenario
     */
    public function testItFailsDuringCommitBeforeTouchingDb(): void
    {
        $connection = new class (['memory' => true], new Driver\SQLite3\Driver()) extends Connection {
            public function commit(): void
            {
                throw new \Exception('Fail before touching the db');
            }

            public function rollBack(): void
            {
                throw new \Exception('Rollback got triggered');
            }
        };

        $this->expectExceptionMessage('Rollback got triggered');
        $connection->transactional(static function (): void {
        });
    }

    /** @param Closure(Connection): void $nestedTransaction */
    #[DataProvider('savepointDeadlockProvider')]
    public function testDeadlockOnSavepoint(string $deadlockingStatement, Closure $nestedTransaction): void
    {
        $driverConnection = self::createStub(DriverConnection::class);
        $driverConnection->method('exec')
            ->willReturnCallback(static function (string $sql) use ($deadlockingStatement): int {
                if ($sql === $deadlockingStatement) {
                    throw self::createStub(Driver\Exception::class);
                }

                return 0;
            });

        $connection = new Connection([], self::createDriverReportingDeadlocks($driverConnection));
        $connection->beginTransaction();

        $this->expectException(DeadlockRolledBackTransaction::class);

        try {
            $nestedTransaction($connection);
        } finally {
            self::assertSame(1, $connection->getTransactionNestingLevel());
        }
    }

    /** @return iterable<string, array{string, Closure(Connection): void}> */
    public static function savepointDeadlockProvider(): iterable
    {
        yield 'creating the savepoint' => [
            'SAVEPOINT',
            static function (Connection $connection): void {
                $connection->beginTransaction();
            },
        ];

        yield 'rolling back to the savepoint' => [
            'ROLLBACK TO SAVEPOINT',
            static function (Connection $connection): void {
                $connection->beginTransaction();
                $connection->rollBack();
            },
        ];
    }

    public function testDeadlockOnCommit(): void
    {
        $driverConnection = $this->createMock(DriverConnection::class);
        $driverConnection->expects(self::once())
            ->method('beginTransaction');
        $driverConnection->method('commit')
            ->willThrowException(self::createStub(Driver\Exception::class));
        $driverConnection->expects(self::once())
            ->method('rollBack');

        $connection = new Connection([], self::createDriverReportingDeadlocks($driverConnection));
        $connection->beginTransaction();

        $this->expectException(DeadlockRolledBackTransaction::class);

        try {
            $connection->commit();
        } finally {
            self::assertFalse($connection->isTransactionActive());
        }
    }

    public function testDeadlockWithFailingTransactionReplacement(): void
    {
        $driverConnection = self::createStub(DriverConnection::class);
        $driverConnection->method('exec')
            ->willThrowException(self::createStub(Driver\Exception::class));
        $driverConnection->method('rollBack')
            ->willThrowException(self::createStub(Driver\Exception::class));
        $driverConnection->method('beginTransaction')
            ->willReturnOnConsecutiveCalls(null, self::throwException(new BadMethodCallException()));

        $connection = new Connection([], self::createDriverReportingDeadlocks($driverConnection));
        $connection->beginTransaction();

        $this->expectException(DeadlockRolledBackTransaction::class);

        $connection->executeStatement('UPDATE deadlock_test SET val = 1');
    }

    /**
     * @param Closure(Connection): void $callback
     * @param class-string<Throwable>   $exception
     */
    #[DataProvider('failedTransactionReplacementProvider')]
    public function testNestedTransactionAfterFailedTransactionReplacement(Closure $callback, string $exception): void
    {
        $deadlock = self::createStub(Driver\Exception::class);

        $driverConnection = self::createStub(DriverConnection::class);
        $driverConnection->method('beginTransaction')
            ->willReturnOnConsecutiveCalls(null, self::throwException(self::createStub(Driver\Exception::class)));
        $driverConnection->method('exec')
            ->willReturnOnConsecutiveCalls(
                self::throwException($deadlock),
                0,
                self::throwException(self::createStub(Driver\Exception::class)),
            );

        $connection = new Connection([], self::createDriver(
            static fn (Driver\Exception $e, ?Query $query): DriverException => match ($e) {
                $deadlock => new DeadlockRolledBackTransaction($e, $query),
                default => new DriverException($e, $query),
            },
            $driverConnection,
        ));
        $connection->beginTransaction();

        try {
            $connection->executeStatement('UPDATE deadlock_test SET val = 1');
        } catch (DeadlockRolledBackTransaction) {
        }

        $this->expectException($exception);

        try {
            $connection->transactional($callback);
        } finally {
            self::assertSame(1, $connection->getTransactionNestingLevel());
        }
    }

    /** @return iterable<string, array{Closure(Connection): void, class-string<Throwable>}> */
    public static function failedTransactionReplacementProvider(): iterable
    {
        yield 'failure' => [
            static function (): void {
                throw new RuntimeException();
            },
            RuntimeException::class,
        ];

        yield 'success' => [
            static function (): void {
            },
            CommitFailedAfterDeadlock::class,
        ];
    }

    public function testRollbackFailureAfterDeadlock(): void
    {
        $driverConnection = self::createStub(DriverConnection::class);
        $driverConnection->method('exec')
            ->willThrowException(self::createStub(Driver\Exception::class));
        $driverConnection->method('rollBack')
            ->willReturnOnConsecutiveCalls(null, self::throwException(self::createStub(Driver\Exception::class)));

        $connection = new Connection([], self::createDriverReportingDeadlocks($driverConnection));
        $connection->beginTransaction();

        try {
            $connection->executeStatement('UPDATE deadlock_test SET val = 1');
        } catch (DeadlockRolledBackTransaction) {
        }

        $connection->rollBack();

        self::assertFalse($connection->isConnected());
    }

    public function testCloseWhileStatementAndResultAreInUse(): void
    {
        $driverConnection          = self::createStub(DriverConnection::class);
        $driverConnectionReference = WeakReference::create($driverConnection);

        $connection = new Connection([], self::createDriverReportingErrors($driverConnection));
        unset($driverConnection);

        $statement = $connection->prepare('SELECT 1');
        $result    = $connection->executeQuery('SELECT 1');
        $connection->close();

        self::assertNull($driverConnectionReference->get());

        unset($statement, $result);
    }

    /** @param Closure(Connection): (Closure(): mixed) $open */
    #[DataProvider('closedConnectionDeadlockProvider')]
    public function testDeadlockOnClosedConnection(Closure $open): void
    {
        $driverResult = self::createStub(Driver\Result::class);
        $driverResult->method('fetchAssociative')
            ->willThrowException(self::createStub(Driver\Exception::class));

        $driverStatement = self::createStub(Driver\Statement::class);
        $driverStatement->method('execute')
            ->willThrowException(self::createStub(Driver\Exception::class));

        $closedConnection = self::createStub(DriverConnection::class);
        $closedConnection->method('prepare')
            ->willReturn($driverStatement);
        $closedConnection->method('query')
            ->willReturn($driverResult);

        $currentConnection = $this->createMock(DriverConnection::class);
        $currentConnection->expects(self::never())
            ->method('rollBack');

        $connection = new Connection([], self::createDriverReportingDeadlocks($closedConnection, $currentConnection));
        unset($closedConnection);

        $use = $open($connection);
        $connection->close();
        // Recorded calls reference the test double, so only the cycle collector frees it.
        gc_collect_cycles();
        $connection->beginTransaction();

        $this->expectException(DeadlockRolledBackTransaction::class);

        try {
            $use();
        } finally {
            self::assertFalse($connection->isRollbackOnly());
        }
    }

    /** @return iterable<string, array{Closure(Connection): (Closure(): mixed)}> */
    public static function closedConnectionDeadlockProvider(): iterable
    {
        yield 'statement' => [
            static function (Connection $connection): Closure {
                $statement = $connection->prepare('UPDATE deadlock_test SET val = 1');

                return static fn (): int|string => $statement->executeStatement();
            },
        ];

        yield 'result' => [
            static function (Connection $connection): Closure {
                $result = $connection->executeQuery('SELECT val FROM deadlock_test');

                return static fn (): mixed => $result->fetchAssociative();
            },
        ];
    }

    public function testBeginTransactionFailure(): void
    {
        $driverConnection = self::createStub(DriverConnection::class);
        $driverConnection->method('beginTransaction')
            ->willThrowException(self::createStub(Driver\Exception::class));

        $connection = new Connection([], self::createDriverReportingErrors($driverConnection));

        $this->expectException(DriverException::class);

        try {
            $connection->beginTransaction();
        } finally {
            self::assertFalse($connection->isTransactionActive());
        }
    }

    public function testTransactionalWithCommitFailure(): void
    {
        $driverConnection = $this->createMock(DriverConnection::class);
        $driverConnection->method('commit')
            ->willThrowException(self::createStub(Driver\Exception::class));
        $driverConnection->expects(self::once())
            ->method('rollBack');

        $connection = new Connection([], self::createDriverReportingErrors($driverConnection));

        $this->expectException(DriverException::class);

        $connection->transactional(static function (): void {
        });
    }

    private static function createDriverReportingDeadlocks(DriverConnection ...$connections): Driver
    {
        return self::createDriver(
            static function (Driver\Exception $exception, ?Query $query): DriverException {
                return new DeadlockRolledBackTransaction($exception, $query);
            },
            ...$connections,
        );
    }

    private static function createDriverReportingErrors(DriverConnection $connection): Driver
    {
        return self::createDriver(
            static function (Driver\Exception $exception, ?Query $query): DriverException {
                return new DriverException($exception, $query);
            },
            $connection,
        );
    }

    /** @param Closure(Driver\Exception, ?Query): DriverException $convert */
    private static function createDriver(Closure $convert, DriverConnection ...$connections): Driver
    {
        $platform = self::createStub(AbstractPlatform::class);
        $platform->method('supportsSavepoints')
            ->willReturn(true);
        $platform->method('createSavePoint')
            ->willReturn('SAVEPOINT');
        $platform->method('rollbackSavePoint')
            ->willReturn('ROLLBACK TO SAVEPOINT');

        $exceptionConverter = self::createStub(ExceptionConverter::class);
        $exceptionConverter->method('convert')
            ->willReturnCallback($convert);

        $driver = self::createStub(Driver::class);
        $driver->method('connect')
            ->willReturnCallback(static function () use (&$connections): DriverConnection {
                $connection = array_shift($connections);
                self::assertNotNull($connection);

                return $connection;
            });
        $driver->method('getDatabasePlatform')
            ->willReturn($platform);
        $driver->method('getExceptionConverter')
            ->willReturn($exceptionConverter);

        return $driver;
    }
}
