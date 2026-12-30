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
