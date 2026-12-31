<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Functional;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Tests\FunctionalTestCase;
use Doctrine\DBAL\Tests\TestUtil;
use PHPUnit\Framework\Attributes\DataProvider;

class EscapedQuestionMarkTest extends FunctionalTestCase
{
    protected function setUp(): void
    {
        if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return;
        }

        self::markTestSkipped('The question mark operators are specific to PostgreSQL');
    }

    /** @param list<string> $params */
    #[DataProvider('escapedQuestionMarkProvider')]
    public function testEscapedQuestionMark(string $sql, array $params, string $expected): void
    {
        self::assertSame($expected, $this->connection->fetchOne($sql, $params));
    }

    public function testStatementWithoutParametersKeepsDollarQuotedQuestionMarks(): void
    {
        $this->connection->executeStatement('DROP VIEW IF EXISTS escaped_question_mark');
        $this->connection->executeStatement('CREATE VIEW escaped_question_mark AS SELECT $$??$$ AS v');

        self::assertSame('??', $this->connection->fetchOne('SELECT v FROM escaped_question_mark'));
    }

    public function testSingleQuestionMarkOperatorWithoutParametersIsKept(): void
    {
        if (! TestUtil::isDriverOneOf('pgsql')) {
            self::markTestSkipped('PDO reads a single question mark as a placeholder');
        }

        $sql = <<<'SQL'
        SELECT CASE WHEN '{"a": 1}'::jsonb ? 'a' THEN 'really??' END
        SQL;

        self::assertSame('really??', $this->connection->fetchOne($sql));
    }

    public function testWordThatEndsInEDoesNotStartAnEscapeString(): void
    {
        if (! TestUtil::isDriverOneOf('pgsql')) {
            self::markTestSkipped('PDO reads the last letter of the word as the start of an escape string');
        }

        $sql = <<<'SQL'
        SELECT name'a\' || '??'
        SQL;

        self::assertSame('a\\??', $this->connection->fetchOne($sql));
    }

    /** @return iterable<string, array{string, list<string>, string}> */
    public static function escapedQuestionMarkProvider(): iterable
    {
        yield 'operator next to a parameter' => [
            <<<'SQL'
            SELECT CASE WHEN '{"a": 1}'::jsonb ?? ? THEN 'yes' ELSE 'no' END
            SQL,
            ['a'],
            'yes',
        ];

        yield 'operator without parameters' => [
            <<<'SQL'
            SELECT CASE WHEN '{"a": 1}'::jsonb ?? 'a' THEN 'yes' ELSE 'no' END
            SQL,
            [],
            'yes',
        ];

        yield 'operator that starts with a question mark' => [
            <<<'SQL'
            SELECT CASE WHEN '{"a": 1}'::jsonb ??| ARRAY['a', 'b'] THEN 'yes' ELSE 'no' END
            SQL,
            [],
            'yes',
        ];

        yield 'escape string with a quote, without parameters' => [
            <<<'SQL'
            SELECT E'it\'s ??'
            SQL,
            [],
            "it's ??",
        ];

        yield 'escape string with a quote, next to a parameter' => [
            <<<'SQL'
            SELECT e'it\'s ?? ?' || ?
            SQL,
            ['!'],
            "it's ?? ?!",
        ];

        yield 'escape string with a doubled quote' => [
            <<<'SQL'
            SELECT E'it''s\' ??'
            SQL,
            [],
            "it's' ??",
        ];

        yield 'operator after an escape string that ends in a backslash' => [
            <<<'SQL'
            SELECT E'\\' || CASE WHEN '{"a": 1}'::jsonb ?? 'a' THEN '??' END
            SQL,
            [],
            '\\??',
        ];

        yield 'unicode escape string' => [
            <<<'SQL'
            SELECT U&'d\0061ta ??' || ?
            SQL,
            ['!'],
            'data ??!',
        ];

        yield 'string literal next to a parameter' => [
            "SELECT 'really??' || ?",
            ['!'],
            'really??!',
        ];

        yield 'string literal without parameters' => [
            "SELECT 'really??'",
            [],
            'really??',
        ];
    }
}
