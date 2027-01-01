<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Driver\API\PostgreSQL;

use Doctrine\DBAL\Driver\API\PostgreSQL\ExceptionConverter;
use Doctrine\DBAL\Driver\PDO\Exception as DriverException;
use Doctrine\DBAL\Exception\ConnectionLost;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExceptionConverterTest extends TestCase
{
    #[DataProvider('connectionLostMessages')]
    public function testConvertsConnectionLostErrors(string $message): void
    {
        $pdoException            = new PDOException($message);
        $pdoException->errorInfo = ['HY000', 7, $message];

        $converted = (new ExceptionConverter())->convert(DriverException::new($pdoException), null);

        self::assertInstanceOf(ConnectionLost::class, $converted);
    }

    /** @return iterable<string, array{string}> */
    public static function connectionLostMessages(): iterable
    {
        yield 'terminating connection' => ['terminating connection due to administrator command'];
        yield 'server closed connection' => ['server closed the connection unexpectedly'];
        yield 'receive failure' => ['could not receive data from server: Connection reset by peer'];
        yield 'send failure' => ['could not send data to server: Broken pipe'];
        yield 'SSL syscall error' => ['SSL SYSCALL error: EOF detected'];
        yield 'SSL closed unexpectedly' => ['SSL connection has been closed unexpectedly'];
        yield 'SSL error' => ['SSL error: unexpected eof while reading'];
        yield 'no connection' => ['no connection to the server'];
    }
}
