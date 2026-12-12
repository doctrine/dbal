<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Functional\SQL;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Tests\FunctionalTestCase;
use Doctrine\DBAL\Tests\TestUtil;

use const PHP_VERSION_ID;

class ParserTest extends FunctionalTestCase
{
    public function testMySQLEscaping(): void
    {
        if (! TestUtil::isDriverOneOf('mysqli', 'pdo_mysql')) {
            self::markTestSkipped('This test requires the mysqli or pdo_mysql driver');
        }

        $result = $this->connection->fetchNumeric("SELECT '\'?', :parameter", ['parameter' => 'value']);

        self::assertEquals(["'?", 'value'], $result);
    }

    public function testMySQLHashComment(): void
    {
        if (! TestUtil::isDriverOneOf('mysqli', 'pdo_mysql')) {
            self::markTestSkipped('This test requires the mysqli or pdo_mysql driver');
        }

        if (TestUtil::isDriverOneOf('pdo_mysql') && PHP_VERSION_ID < 80400) {
            self::markTestSkipped('pdo_mysql before PHP 8.4 does not treat # as a comment.');
        }

        $result = $this->connection->fetchFirstColumn(
            "SELECT 1 # isn't ? or :this\nFROM DUAL WHERE 1 IN (:ids)",
            ['ids' => [1, 2]],
            ['ids' => ArrayParameterType::INTEGER],
        );

        self::assertEquals([1], $result);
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
}
