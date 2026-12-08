<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Functional\SQL;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Tests\FunctionalTestCase;
use Doctrine\DBAL\Tests\TestUtil;
use PHPUnit\Framework\Attributes\DataProvider;

class ParserTest extends FunctionalTestCase
{
    #[DataProvider('quotedIdentifierProvider')]
    public function testNamedParameterWithQuotedIdentifier(string $identifier): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $sql      = $platform->getDummySelectSQL("'value' AS " . $platform->quoteSingleIdentifier($identifier));

        self::assertSame('value', $this->connection->fetchOne($sql . " WHERE :value = 'value'", ['value' => 'value']));
    }

    #[DataProvider('quotedIdentifierProvider')]
    public function testArrayParameterWithQuotedIdentifier(string $identifier): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $sql      = $platform->getDummySelectSQL("'value' AS " . $platform->quoteSingleIdentifier($identifier));

        self::assertSame('value', $this->connection->fetchOne(
            $sql . " WHERE 'value' IN (?)",
            [['value']],
            [ArrayParameterType::STRING],
        ));
    }

    /** @return iterable<string, array{string}> */
    public static function quotedIdentifierProvider(): iterable
    {
        yield 'positional placeholder after closing bracket' => ['column]?'];
        yield 'consecutive closing brackets' => ['column]]?'];
        yield 'separated closing brackets' => ['column]name]?'];
        yield 'closing bracket at end' => ['column]?]'];
        yield 'named placeholder before closing bracket' => ['column:missing]?'];
        yield 'placeholder before closing bracket' => ['column:missing?]'];
    }

    public function testColonAfterClosingBracketInQuotedIdentifier(): void
    {
        if (TestUtil::isDriverOneOf('pdo_sqlsrv')) {
            self::markTestSkipped('pdo_sqlsrv misinterprets colons after escaped closing brackets in identifiers.');
        }

        $platform = $this->connection->getDatabasePlatform();
        $sql      = $platform->getDummySelectSQL("'value' AS " . $platform->quoteSingleIdentifier('column]:missing'));

        self::assertSame('value', $this->connection->fetchOne($sql . " WHERE :value = 'value'", ['value' => 'value']));
    }

    public function testMySQLEscaping(): void
    {
        if (! TestUtil::isDriverOneOf('mysqli', 'pdo_mysql')) {
            self::markTestSkipped('This test requires the mysqli or pdo_mysql driver');
        }

        $result = $this->connection->fetchNumeric("SELECT '\'?', :parameter", ['parameter' => 'value']);

        self::assertEquals(["'?", 'value'], $result);
    }

    public function testPostgreSQLJSONBQuestionOperator(): void
    {
        if (! TestUtil::isDriverOneOf('pdo_pgsql')) {
            self::markTestSkipped('This test requires the pdo_pgsql driver.');
        }

        $result = $this->connection->fetchOne('SELECT \'{"a":null}\'::jsonb ?? :key', ['key' => 'a']);

        if (TestUtil::isPdoStringifyFetchesEnabled()) {
            self::assertSame('1', $result);
        } else {
            self::assertTrue($result);
        }
    }

    public function testPostgreSQLArraySubscriptWithNamedParameter(): void
    {
        if (! TestUtil::isDriverOneOf('pgsql', 'pdo_pgsql')) {
            self::markTestSkipped('This test requires a PostgreSQL driver.');
        }

        self::assertSame(['{1}', 'value', '{2}'], $this->connection->fetchNumeric(
            'SELECT ARRAY[foo[1]], :value, ARRAY[2] FROM (SELECT ARRAY[1] AS foo) t',
            ['value' => 'value'],
        ));
    }
}
