<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Functional\Schema;

use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ColumnDiff;
use Doctrine\DBAL\Schema\Exception\ForeignKeyConstraintViolation;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\SQLiteSchemaManager;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Schema\UniqueConstraint;
use Doctrine\DBAL\Types\BlobType;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Doctrine\Deprecations\PHPUnit\VerifyDeprecations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

use function array_map;
use function array_shift;
use function array_values;
use function assert;

class SQLiteSchemaManagerTest extends SchemaManagerFunctionalTestCase
{
    use VerifyDeprecations;

    protected function supportsPlatform(AbstractPlatform $platform): bool
    {
        return $platform instanceof SQLitePlatform;
    }

    /**
     * SQLITE does not support databases.
     */
    public function testIntrospectDatabaseNames(): void
    {
        $this->expectException(Exception::class);

        $this->schemaManager->introspectDatabaseNames();
    }

    public function createListTableColumns(): Table
    {
        $table = parent::createListTableColumns();
        $table->getColumn('id')->setAutoincrement(true);

        return $table;
    }

    /** @throws Exception */
    public function testListForeignKeysFromExistingDatabase(): void
    {
        $this->connection->executeStatement('DROP TABLE IF EXISTS user');
        $this->connection->executeStatement(<<<'EOS'
CREATE TABLE user (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    page INTEGER CONSTRAINT FK_1 REFERENCES page (key) DEFERRABLE INITIALLY DEFERRED,
    parent INTEGER REFERENCES user(id) ON DELETE CASCADE
)
EOS);

        $expected = [
            new ForeignKeyConstraint(
                ['page'],
                'page',
                ['key'],
                'FK_1',
                ['onUpdate' => 'NO ACTION', 'onDelete' => 'NO ACTION', 'deferrable' => true, 'deferred' => true],
            ),
            new ForeignKeyConstraint(
                ['parent'],
                'user',
                ['id'],
                '',
                ['onUpdate' => 'NO ACTION', 'onDelete' => 'CASCADE', 'deferrable' => false, 'deferred' => false],
            ),
        ];

        $this->expectNoDeprecationWithIdentifier('https://github.com/doctrine/dbal/pull/6701');

        self::assertEquals($expected, $this->schemaManager->listTableForeignKeys('user'));
    }

    public function testListForeignKeysWithImplicitColumnsFromIncompleteSchema(): void
    {
        $this->connection->executeStatement('DROP TABLE IF EXISTS t1');
        $this->connection->executeStatement(<<<'EOS'
CREATE TABLE t1 (
    id INTEGER,
    t2_id INTEGER,
    FOREIGN KEY (t2_id) REFERENCES t2
)
EOS);

        $this->expectDeprecationWithIdentifier('https://github.com/doctrine/dbal/pull/6701');

        $expected = [
            new ForeignKeyConstraint(
                ['t2_id'],
                't2',
                [], // @phpstan-ignore argument.type
                '',
                ['onUpdate' => 'NO ACTION', 'onDelete' => 'NO ACTION', 'deferrable' => false, 'deferred' => false],
            ),
        ];

        try {
            self::assertEquals($expected, $this->schemaManager->listTableForeignKeys('t1'));
        } finally {
            // Leaving t1 behind would poison the schema for the other tests that use introspectTables(),
            // since it does not tolerate incomplete schemas.
            $this->connection->executeStatement('DROP TABLE t1');
        }
    }

    public function testColumnCollation(): void
    {
        $table = Table::editor()
            ->setUnquotedName('test_collation')
            ->setColumns(
                Column::editor()
                    ->setUnquotedName('id')
                    ->setTypeName(Types::INTEGER)
                    ->create(),
                Column::editor()
                    ->setUnquotedName('text')
                    ->setTypeName(Types::TEXT)
                    ->create(),
                Column::editor()
                    ->setUnquotedName('foo')
                    ->setTypeName(Types::TEXT)
                    ->setCollation('BINARY')
                    ->create(),
                Column::editor()
                    ->setUnquotedName('bar')
                    ->setTypeName(Types::TEXT)
                    ->setCollation('NOCASE')
                    ->create(),
            )
            ->create();

        $this->dropAndCreateTable($table);

        [$id, $text, $foo, $bar] = $this->schemaManager->introspectTableColumnsByUnquotedName('test_collation');

        self::assertNull($id->getCollation());
        self::assertEquals('BINARY', $text->getCollation());
        self::assertEquals('BINARY', $foo->getCollation());
        self::assertEquals('NOCASE', $bar->getCollation());
    }

    /**
     * SQLite stores BINARY columns as BLOB
     */
    protected function assertBinaryColumnIsValid(Table $table, string $columnName, int $expectedLength): void
    {
        self::assertInstanceOf(BlobType::class, $table->getColumn($columnName)->getType());
    }

    /**
     * SQLite stores VARBINARY columns as BLOB
     */
    protected function assertVarBinaryColumnIsValid(Table $table, string $columnName, int $expectedLength): void
    {
        self::assertInstanceOf(BlobType::class, $table->getColumn($columnName)->getType());
    }

    public function testListTableColumnsWithWhitespacesInTypeDeclarations(): void
    {
        $sql = <<<'SQL'
CREATE TABLE dbal_1779 (
    foo VARCHAR (64) ,
    bar TEXT (100)
)
SQL;

        $this->connection->executeStatement($sql);

        $columns = $this->schemaManager->introspectTableColumnsByUnquotedName('dbal_1779');

        self::assertCount(2, $columns);
        [$foo, $bar] = $columns;

        self::assertSame(Type::getType(Types::STRING), $foo->getType());
        self::assertSame(Type::getType(Types::TEXT), $bar->getType());

        self::assertSame(64, $foo->getLength());
        self::assertSame(100, $bar->getLength());
    }

    public function testListTableColumnsWithMixedCaseInTypeDeclarations(): void
    {
        $sql = <<<'SQL'
CREATE TABLE dbal_mixed (
    foo VarChar (64),
    bar Text (100)
)
SQL;

        $this->connection->executeStatement($sql);

        $columns = $this->schemaManager->introspectTableColumnsByUnquotedName('dbal_mixed');

        self::assertCount(2, $columns);
        [$foo, $bar] = $columns;

        self::assertSame(Type::getType(Types::STRING), $foo->getType());
        self::assertSame(Type::getType(Types::TEXT), $bar->getType());
    }

    public function testIntrospectTableColumnsWithWhitespaceInTypeParameters(): void
    {
        $this->createTableWithWhitespaceInTypeParameters();

        [$name, $price] = $this->schemaManager->introspectTableColumnsByUnquotedName('products');

        self::assertSame(64, $name->getLength());
        self::assertSame(10, $price->getPrecision());
        self::assertSame(2, $price->getScale());
    }

    public function testIntrospectSchemaWithWhitespaceInTypeParameters(): void
    {
        $this->createTableWithWhitespaceInTypeParameters();

        $table = $this->schemaManager->introspectSchema()->getTable('products');

        self::assertSame(64, $table->getColumn('name')->getLength());
        self::assertSame(10, $table->getColumn('price')->getPrecision());
        self::assertSame(2, $table->getColumn('price')->getScale());
    }

    private function createTableWithWhitespaceInTypeParameters(): void
    {
        $this->dropTableIfExists('products');
        $this->connection->executeStatement('CREATE TABLE products (name VARCHAR( 64 ), price DECIMAL( 10 , 2 ))');
    }

    public function testIntrospectTableColumnsWithUntypedColumn(): void
    {
        $this->createTableWithUntypedColumn();

        $columns = $this->schemaManager->introspectTableColumnsByUnquotedName('untyped_column');

        self::assertCount(1, $columns);
        self::assertSame(Types::BLOB, $columns[0]->getTypeName());
    }

    public function testIntrospectSchemaWithUntypedColumn(): void
    {
        $this->createTableWithUntypedColumn();

        $column = $this->schemaManager->introspectSchema()
            ->getTable('untyped_column')
            ->getColumn('untyped');

        self::assertSame(Types::BLOB, $column->getTypeName());
    }

    private function createTableWithUntypedColumn(): void
    {
        $this->dropTableIfExists('untyped_column');
        $this->connection->executeStatement('CREATE TABLE untyped_column (untyped)');
    }

    public function testIntrospectTablesWithInternalTables(): void
    {
        $tableNames = $this->createInternalTables();
        $tables     = $this->schemaManager->introspectTables();

        foreach ($tableNames as $tableName) {
            self::assertNull($this->findObjectByShortestName($tables, $tableName));
        }
    }

    public function testIntrospectSchemaWithInternalTables(): void
    {
        $tableNames = $this->createInternalTables();
        $schema     = $this->schemaManager->introspectSchema();

        foreach ($tableNames as $tableName) {
            self::assertFalse($schema->hasTable($tableName));
        }
    }

    public function testTablesExistWithInternalTables(): void
    {
        $tableNames = $this->createInternalTables();

        foreach ($tableNames as $tableName) {
            self::assertFalse($this->schemaManager->tablesExist([$tableName]));
        }
    }

    public function testIntrospectColumnsOfInternalTables(): void
    {
        $tableNames = $this->createInternalTables();

        foreach ($tableNames as $tableName) {
            self::assertSame([], $this->schemaManager->introspectTableColumnsByUnquotedName($tableName));
        }
    }

    /**
     * Runs ANALYZE, which can make SQLite create internal tables, and returns the names of all internal tables.
     * Skips the test if there are none.
     *
     * @link https://www.sqlite.org/fileformat2.html#intschema
     *
     * @return list<non-empty-string>
     */
    private function createInternalTables(): array
    {
        $this->connection->executeStatement('ANALYZE');

        /** @var list<non-empty-string> $tableNames */
        $tableNames = $this->connection->fetchFirstColumn(<<<'SQL'
            SELECT name
            FROM sqlite_master
            WHERE type = 'table'
              AND name LIKE 'sqlite\_%' ESCAPE '\'
            SQL);

        if ($tableNames === []) {
            self::markTestSkipped('SQLite has created no internal tables.');
        }

        return $tableNames;
    }

    public function testPrimaryKeyAutoIncrement(): void
    {
        $table = Table::editor()
            ->setUnquotedName('test_pk_auto_increment')
            ->setColumns(
                Column::editor()
                    ->setUnquotedName('id')
                    ->setTypeName(Types::INTEGER)
                    ->create(),
                Column::editor()
                    ->setUnquotedName('text')
                    ->setTypeName(Types::TEXT)
                    ->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()
                    ->setUnquotedColumnNames('id')
                    ->create(),
            )
            ->create();

        $this->dropAndCreateTable($table);

        $this->connection->insert('test_pk_auto_increment', ['text' => '1']);

        $this->connection->executeStatement('DELETE FROM test_pk_auto_increment');

        $this->connection->insert('test_pk_auto_increment', ['text' => '2']);

        $lastUsedIdAfterDelete = (int) $this->connection->fetchOne(
            'SELECT id FROM test_pk_auto_increment WHERE text = "2"',
        );

        // with an empty table, non autoincrement rowid is always 1
        self::assertEquals(1, $lastUsedIdAfterDelete);
    }

    public function testOnlyOwnCommentIsParsed(): void
    {
        $table = Table::editor()
            ->setUnquotedName('own_column_comment')
            ->setColumns(
                Column::editor()
                    ->setUnquotedName('col1')
                    ->setTypeName(Types::STRING)
                    ->setLength(16)
                    ->create(),
                Column::editor()
                    ->setUnquotedName('col2')
                    ->setTypeName(Types::STRING)
                    ->setLength(16)
                    ->setComment('Column #2')
                    ->create(),
                Column::editor()
                    ->setUnquotedName('col3')
                    ->setTypeName(Types::STRING)
                    ->setLength(16)
                    ->create(),
            )
            ->create();

        $sm = $this->connection->createSchemaManager();
        $sm->createTable($table);

        self::assertSame('', $sm->introspectTableByUnquotedName('own_column_comment')
            ->getColumn('col1')
            ->getComment());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testIntrospectWithoutRowidTableOption(bool $withoutRowid): void
    {
        $table = Table::editor()
            ->setUnquotedName('dbal_without_rowid')
            ->setColumns(
                Column::editor()
                    ->setUnquotedName('id')
                    ->setTypeName(Types::INTEGER)
                    ->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()
                    ->setUnquotedColumnNames('id')
                    ->create(),
            )
            ->setOptions(['without_rowid' => $withoutRowid])
            ->create();

        $this->dropAndCreateTable($table);

        $onlineTable = $this->schemaManager->introspectTableByUnquotedName('dbal_without_rowid');

        self::assertSame($withoutRowid, $onlineTable->getOption('without_rowid'));
    }

    public function testIntrospectWithoutRowidTableOptionFollowedByAnotherOption(): void
    {
        $this->dropTableIfExists('dbal_without_rowid_strict');

        $ddl = <<<'DDL'
        CREATE TABLE dbal_without_rowid_strict (
            id INTEGER NOT NULL,
            PRIMARY KEY (id)
        ) WITHOUT ROWID, STRICT
        DDL;

        $this->connection->executeStatement($ddl);

        $onlineTable = $this->schemaManager->introspectTableByUnquotedName('dbal_without_rowid_strict');

        self::assertTrue($onlineTable->getOption('without_rowid'));
    }

    public function testIntrospectColumnNamedLikeWithoutRowidTableOption(): void
    {
        $this->dropTableIfExists('dbal_without_rowid_column');

        $ddl = <<<'DDL'
        CREATE TABLE dbal_without_rowid_column (
            id INTEGER NOT NULL,
            "without rowid" TEXT
        )
        DDL;

        $this->connection->executeStatement($ddl);

        $onlineTable = $this->schemaManager->introspectTableByUnquotedName('dbal_without_rowid_column');

        self::assertFalse($onlineTable->getOption('without_rowid'));
    }

    public function testNonSimpleAlterTableCreatedFromDDL(): void
    {
        $this->dropTableIfExists('nodes');

        $ddl = <<<'DDL'
        CREATE TABLE nodes (
            id        INTEGER NOT NULL,
            parent_id INTEGER,
            name      TEXT,
            PRIMARY KEY (id),
            FOREIGN KEY (parent_id) REFERENCES nodes (id)
        )
        DDL;

        $this->connection->executeStatement($ddl);

        $schemaManager = $this->connection->createSchemaManager();

        $table1 = $schemaManager->introspectTable('nodes');
        $table2 = $table1->edit()
            ->addIndex(
                Index::editor()
                    ->setUnquotedName('idx_name')
                    ->setUnquotedColumnNames('name')
                    ->create(),
            )
            ->create();

        $comparator = $schemaManager->createComparator();
        $diff       = $comparator->compareTables($table1, $table2);

        $schemaManager->alterTable($diff);

        $table = $schemaManager->introspectTable('nodes');
        $index = $table->getIndex('idx_name');
        self::assertSame(['name'], $index->getColumns());
    }

    public function testAlterTableWithSchema(): void
    {
        $this->dropTableIfExists('t');

        $table = Table::editor()
            ->setUnquotedName('t', 'main')
            ->setColumns(
                Column::editor()
                    ->setUnquotedName('a')
                    ->setTypeName(Types::INTEGER)
                    ->create(),
            )
            ->create();

        $this->schemaManager->createTable($table);

        [$column] = $this->schemaManager->introspectTableColumnsByUnquotedName('t');

        self::assertUnqualifiedNameEquals(UnqualifiedName::unquoted('a'), $column->getObjectName());

        $tableDiff = new TableDiff($table, changedColumns: [
            'a' => new ColumnDiff(
                Column::editor()
                    ->setUnquotedName('a')
                    ->setTypeName(Types::INTEGER)
                    ->create(),
                Column::editor()
                    ->setUnquotedName('b')
                    ->setTypeName(Types::INTEGER)
                    ->create(),
            ),
        ]);
        $this->schemaManager->alterTable($tableDiff);

        [$column] = $this->schemaManager->introspectTableColumnsByUnquotedName('t');

        self::assertUnqualifiedNameEquals(UnqualifiedName::unquoted('b'), $column->getObjectName());
    }

    /** @throws Exception */
    public function testIntrospectMultipleAnonymousForeignKeyConstraints(): void
    {
        $this->dropTableIfExists('album');
        $this->dropTableIfExists('song');

        $ddl = <<<'DDL'
        CREATE TABLE artist(
          id INTEGER,
          name TEXT,
          PRIMARY KEY(id)
        );

        CREATE TABLE album(
          id INTEGER,
          name TEXT,
          PRIMARY KEY(id)
        );

        CREATE TABLE song(
          id     INTEGER,
          album_id INTEGER,
          artist_id INTEGER,
          FOREIGN KEY(album_id) REFERENCES album(id),
          FOREIGN KEY(artist_id) REFERENCES artist(id)
        );
        DDL;

        $this->connection->executeStatement($ddl);

        $schemaManager = $this->connection->createSchemaManager();

        $song = $schemaManager->introspectTable('song');

        /** @var list<ForeignKeyConstraint> $foreignKeys */
        $foreignKeys = array_values($song->getForeignKeys());
        self::assertCount(2, $foreignKeys);

        $foreignKey1 = $foreignKeys[0];
        self::assertNull($foreignKey1->getObjectName());

        self::assertSame(['album_id'], $foreignKey1->getLocalColumns());
        self::assertSame(['id'], $foreignKey1->getForeignColumns());

        $foreignKey2 = $foreignKeys[1];
        self::assertNull($foreignKey2->getObjectName());

        self::assertSame(['artist_id'], $foreignKey2->getLocalColumns());
        self::assertSame(['id'], $foreignKey2->getForeignColumns());
    }

    /** @throws Exception */
    public function testIntrospectMultipleAnonymousUniqueConstraints(): void
    {
        $this->dropTableIfExists('t');

        $this->connection->executeStatement(<<<'DDL'
        CREATE TABLE t (
          a INTEGER,
          b INTEGER,
          UNIQUE (a),
          UNIQUE (b)
        )
        DDL);

        $table = $this->schemaManager->introspectTableByUnquotedName('t');

        /** @var list<UniqueConstraint> $uniqueConstraints */
        $uniqueConstraints = array_values($table->getUniqueConstraints());
        self::assertCount(2, $uniqueConstraints);

        foreach ($uniqueConstraints as $uniqueConstraint) {
            self::assertNull($uniqueConstraint->getObjectName());
        }
    }

    /** @throws Exception */
    public function testIntrospectMultipleNamedUniqueConstraints(): void
    {
        $this->dropTableIfExists('t');

        // SQLite does not report a unique constraint's declared name; it must be reconstructed and
        // matched to the right constraint by declaration order.
        $this->connection->executeStatement(<<<'DDL'
        CREATE TABLE t (
          a INTEGER,
          b INTEGER,
          c INTEGER,
          d INTEGER,
          PRIMARY KEY (a, b),
          CONSTRAINT uq_c UNIQUE (c),
          CONSTRAINT uq_d UNIQUE (d)
        )
        DDL);

        $table = $this->schemaManager->introspectTableByUnquotedName('t');

        $namesByColumn = [];
        foreach ($table->getUniqueConstraints() as $uniqueConstraint) {
            $name = $uniqueConstraint->getObjectName();
            self::assertNotNull($name);

            $columns = array_map(
                static fn (UnqualifiedName $column): string => $column->getIdentifier()->getValue(),
                $uniqueConstraint->getColumnNames(),
            );
            self::assertCount(1, $columns);

            $namesByColumn[$columns[0]] = $name->getIdentifier()->getValue();
        }

        self::assertSame(['c' => 'uq_c', 'd' => 'uq_d'], $namesByColumn);
    }

    /** @throws Exception */
    public function testNoWhitespaceInForeignKeyReference(): void
    {
        $this->dropTableIfExists('notes');
        $this->dropTableIfExists('users');

        $ddl = <<<'DDL'
        CREATE TABLE "users" (
            "id" INTEGER
        );

        CREATE TABLE "notes" (
            "id" INTEGER,
            "created_by" INTEGER,
            FOREIGN KEY("created_by") REFERENCES "users"("id"));
        DDL;

        $this->connection->executeStatement($ddl);
        $notes = $this->schemaManager->introspectTable('notes');

        /** @var list<ForeignKeyConstraint> $foreignKeys */
        $foreignKeys = array_values($notes->getForeignKeys());
        self::assertCount(1, $foreignKeys);

        $foreignKey = $foreignKeys[0];

        self::assertSame(['created_by'], $foreignKey->getLocalColumns());
        self::assertSame('users', $foreignKey->getForeignTableName());
        self::assertSame(['id'], $foreignKey->getForeignColumns());
    }

    /** @throws Exception */
    public function testShorthandInForeignKeyReference(): void
    {
        $this->dropTableIfExists('artist');
        $this->dropTableIfExists('track');

        $ddl = <<<'DDL'
        CREATE TABLE artist(
            artistid INTEGER PRIMARY KEY,
            artistname TEXT
        );

        CREATE TABLE track(
            trackid INTEGER,
            trackname TEXT,
            trackartist INTEGER REFERENCES artist
        );
        DDL;

        $this->connection->executeStatement($ddl);

        $schemaManager = $this->connection->createSchemaManager();

        $song = $schemaManager->introspectTable('track');

        /** @var list<ForeignKeyConstraint> $foreignKeys */
        $foreignKeys = array_values($song->getForeignKeys());
        self::assertCount(1, $foreignKeys);

        $foreignKey1 = $foreignKeys[0];
        self::assertNull($foreignKey1->getObjectName());

        self::assertSame(['trackartist'], $foreignKey1->getLocalColumns());
        self::assertSame(['artistid'], $foreignKey1->getForeignColumns());
    }

    /** @throws Exception */
    public function testMigrateSchemaPreservesChildRowsWhenAlteringReferencedParentTable(): void
    {
        self::assertSame(1, (int) $this->connection->fetchOne('PRAGMA foreign_keys'));

        $this->dropTableIfExists('fk_rebuild_restricted');
        $this->dropTableIfExists('fk_rebuild_orphans');
        $this->dropTableIfExists('fk_rebuild_children');
        $this->dropTableIfExists('fk_rebuild_parents');

        try {
            $this->connection->executeStatement(
                'CREATE TABLE fk_rebuild_parents (id INTEGER PRIMARY KEY, code TEXT)',
            );
            $this->connection->executeStatement(
                'CREATE TABLE fk_rebuild_children ('
                . 'id INTEGER PRIMARY KEY, '
                . 'parent_id INTEGER REFERENCES fk_rebuild_parents(id) ON DELETE CASCADE, '
                . 'note TEXT)',
            );
            $this->connection->executeStatement(
                'CREATE TABLE fk_rebuild_orphans ('
                . 'id INTEGER PRIMARY KEY, '
                . 'parent_id INTEGER REFERENCES fk_rebuild_parents(id) ON DELETE SET NULL, '
                . 'note TEXT)',
            );
            $this->connection->executeStatement(
                'CREATE TABLE fk_rebuild_restricted ('
                . 'id INTEGER PRIMARY KEY, '
                . 'parent_id INTEGER REFERENCES fk_rebuild_parents(id) ON DELETE RESTRICT, '
                . 'note TEXT)',
            );

            $this->connection->executeStatement("INSERT INTO fk_rebuild_parents VALUES (1, 'a'), (2, 'b')");
            $this->connection->executeStatement(
                "INSERT INTO fk_rebuild_children VALUES (10, 1, 'c1'), (11, 1, 'c2'), (12, 2, 'c3')",
            );
            $this->connection->executeStatement(
                "INSERT INTO fk_rebuild_orphans VALUES (20, 1, 'o1'), (21, 2, 'o2')",
            );
            $this->connection->executeStatement(
                "INSERT INTO fk_rebuild_restricted VALUES (30, 1, 'r1')",
            );

            $toSchema = clone $this->schemaManager->introspectSchema();
            $toSchema->getTable('fk_rebuild_parents')->modifyColumn('code', ['notnull' => true]);

            $this->schemaManager->migrateSchema($toSchema);

            self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM fk_rebuild_parents'));
            self::assertSame(3, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM fk_rebuild_children'));
            self::assertSame(
                2,
                (int) $this->connection->fetchOne(
                    'SELECT COUNT(*) FROM fk_rebuild_orphans WHERE parent_id IS NOT NULL',
                ),
            );
            self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM fk_rebuild_restricted'));
            self::assertSame(1, (int) $this->connection->fetchOne('PRAGMA foreign_keys'));
            self::assertTrue(
                $this->schemaManager->introspectTable('fk_rebuild_parents')->getColumn('code')->getNotnull(),
            );
        } finally {
            $this->dropTableIfExists('fk_rebuild_restricted');
            $this->dropTableIfExists('fk_rebuild_orphans');
            $this->dropTableIfExists('fk_rebuild_children');
            $this->dropTableIfExists('fk_rebuild_parents');
        }
    }

    /** @throws Exception */
    public function testAlterTablePreservesChildRowsWhenForeignKeysEnabled(): void
    {
        self::assertSame(1, (int) $this->connection->fetchOne('PRAGMA foreign_keys'));

        $this->dropTableIfExists('fk_alter_orphans');
        $this->dropTableIfExists('fk_alter_children');
        $this->dropTableIfExists('fk_alter_parents');

        try {
            $this->connection->executeStatement(
                'CREATE TABLE fk_alter_parents (id INTEGER PRIMARY KEY, code TEXT)',
            );
            $this->connection->executeStatement(
                'CREATE TABLE fk_alter_children ('
                . 'id INTEGER PRIMARY KEY, '
                . 'parent_id INTEGER REFERENCES fk_alter_parents(id) ON DELETE CASCADE)',
            );
            $this->connection->executeStatement(
                'CREATE TABLE fk_alter_orphans ('
                . 'id INTEGER PRIMARY KEY, '
                . 'parent_id INTEGER REFERENCES fk_alter_parents(id) ON DELETE SET NULL)',
            );

            $this->connection->executeStatement("INSERT INTO fk_alter_parents VALUES (1, 'a'), (2, 'b')");
            $this->connection->executeStatement('INSERT INTO fk_alter_children VALUES (10, 1), (11, 2)');
            $this->connection->executeStatement('INSERT INTO fk_alter_orphans VALUES (20, 1), (21, 2)');

            $oldTable = $this->schemaManager->introspectTable('fk_alter_parents');
            $newTable = clone $oldTable;
            $newTable->modifyColumn('code', ['notnull' => true]);

            $diff = $this->schemaManager->createComparator()->compareTables($oldTable, $newTable);

            $this->schemaManager->alterTable($diff);

            self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM fk_alter_parents'));
            self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM fk_alter_children'));
            self::assertSame(
                2,
                (int) $this->connection->fetchOne('SELECT COUNT(*) FROM fk_alter_orphans WHERE parent_id IS NOT NULL'),
            );
            self::assertSame(1, (int) $this->connection->fetchOne('PRAGMA foreign_keys'));
            self::assertTrue(
                $this->schemaManager->introspectTable('fk_alter_parents')->getColumn('code')->getNotnull(),
            );
        } finally {
            $this->dropTableIfExists('fk_alter_orphans');
            $this->dropTableIfExists('fk_alter_children');
            $this->dropTableIfExists('fk_alter_parents');
        }
    }

    /** @throws Exception */
    public function testAlterTableDoesNotEnableForeignKeysWhenOriginallyDisabled(): void
    {
        $this->dropTableIfExists('fk_disabled_parents');

        try {
            $this->connection->executeStatement('CREATE TABLE fk_disabled_parents (id INTEGER PRIMARY KEY, code TEXT)');
            $this->connection->executeStatement('PRAGMA foreign_keys = OFF');

            $oldTable = $this->schemaManager->introspectTable('fk_disabled_parents');
            $newTable = clone $oldTable;
            $newTable->modifyColumn('code', ['notnull' => true]);

            $diff = $this->schemaManager->createComparator()->compareTables($oldTable, $newTable);

            $this->schemaManager->alterTable($diff);

            self::assertSame(0, (int) $this->connection->fetchOne('PRAGMA foreign_keys'));
            self::assertTrue(
                $this->schemaManager->introspectTable('fk_disabled_parents')->getColumn('code')->getNotnull(),
            );
        } finally {
            $this->connection->executeStatement('PRAGMA foreign_keys = ON');
            $this->dropTableIfExists('fk_disabled_parents');
        }
    }

    /** @throws Exception */
    public function testAlterTableRestoresForeignKeysAndRollsBackAfterFailure(): void
    {
        self::assertSame(1, (int) $this->connection->fetchOne('PRAGMA foreign_keys'));

        $this->dropTableIfExists('fk_fail_children');
        $this->dropTableIfExists('fk_fail_parents');

        try {
            $this->connection->executeStatement('CREATE TABLE fk_fail_parents (id INTEGER PRIMARY KEY, code TEXT)');
            $this->connection->executeStatement(
                'CREATE TABLE fk_fail_children ('
                . 'id INTEGER PRIMARY KEY, '
                . 'parent_id INTEGER REFERENCES fk_fail_parents(id) ON DELETE CASCADE)',
            );
            $this->connection->executeStatement('INSERT INTO fk_fail_parents VALUES (1, NULL)');
            $this->connection->executeStatement('INSERT INTO fk_fail_children VALUES (10, 1)');

            $oldTable = $this->schemaManager->introspectTable('fk_fail_parents');
            $newTable = clone $oldTable;
            $newTable->modifyColumn('code', ['notnull' => true]);

            $diff = $this->schemaManager->createComparator()->compareTables($oldTable, $newTable);

            try {
                $this->schemaManager->alterTable($diff);
                self::fail('Expected altering a column with NULL values to NOT NULL to fail.');
            } catch (Exception) {
            }

            self::assertSame(1, (int) $this->connection->fetchOne('PRAGMA foreign_keys'));
            self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM fk_fail_parents'));
            self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM fk_fail_children'));
            self::assertFalse(
                $this->schemaManager->introspectTable('fk_fail_parents')->getColumn('code')->getNotnull(),
            );
        } finally {
            $this->dropTableIfExists('fk_fail_children');
            $this->dropTableIfExists('fk_fail_parents');
        }
    }

    /** @throws Exception */
    public function testCreateForeignKeyRollsBackWhenForeignKeyCheckFails(): void
    {
        self::assertSame(1, (int) $this->connection->fetchOne('PRAGMA foreign_keys'));

        $this->dropTableIfExists('fk_check_children');
        $this->dropTableIfExists('fk_check_parents');

        try {
            $this->connection->executeStatement('CREATE TABLE fk_check_parents (id INTEGER PRIMARY KEY)');
            $this->connection->executeStatement(
                'CREATE TABLE fk_check_children (id INTEGER PRIMARY KEY, parent_id INTEGER)',
            );
            $this->connection->executeStatement('INSERT INTO fk_check_parents VALUES (1)');
            $this->connection->executeStatement('INSERT INTO fk_check_children VALUES (10, 999)');

            try {
                $this->schemaManager->createForeignKey(
                    new ForeignKeyConstraint(['parent_id'], 'fk_check_parents', ['id'], 'fk_invalid'),
                    'fk_check_children',
                );
                self::fail('Expected adding a foreign key violated by existing rows to fail.');
            } catch (ForeignKeyConstraintViolation $e) {
                self::assertStringContainsString('fk_check_children', $e->getMessage());
                self::assertStringContainsString('fk_check_parents', $e->getMessage());
            }

            self::assertSame(1, (int) $this->connection->fetchOne('PRAGMA foreign_keys'));
            self::assertSame([], $this->schemaManager->listTableForeignKeys('fk_check_children'));
            self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM fk_check_children'));
        } finally {
            $this->dropTableIfExists('fk_check_children');
            $this->dropTableIfExists('fk_check_parents');
        }
    }

    /** @throws Exception */
    #[TestWith(['fk_other_children'])]
    #[TestWith(['fk_ref_children'])]
    public function testAlterTableRollsBackWhenParentRebuildBreaksReferencingForeignKey(string $tempTable): void
    {
        self::assertSame(1, (int) $this->connection->fetchOne('PRAGMA foreign_keys'));

        $this->dropTableIfExists('fk_ref_children');
        $this->dropTableIfExists('fk_ref_parents');

        try {
            $this->connection->executeStatement(
                'CREATE TABLE fk_ref_parents (id INTEGER PRIMARY KEY, code TEXT NOT NULL)',
            );
            $this->connection->executeStatement(
                'CREATE UNIQUE INDEX uq_fk_ref_parents_code ON fk_ref_parents (code)',
            );
            $this->connection->executeStatement(
                'CREATE TABLE fk_ref_children ('
                . 'id INTEGER PRIMARY KEY, '
                . 'parent_code TEXT REFERENCES fk_ref_parents(code))',
            );
            $this->connection->executeStatement("INSERT INTO fk_ref_parents VALUES (1, 'a')");
            $this->connection->executeStatement("INSERT INTO fk_ref_children VALUES (10, 'a')");

            $this->connection->executeStatement('CREATE TEMP TABLE ' . $tempTable . ' (id INTEGER)');

            $oldTable = $this->schemaManager->introspectTable('fk_ref_parents');
            $newTable = clone $oldTable;
            $newTable->dropIndex('uq_fk_ref_parents_code');

            $diff = $this->schemaManager->createComparator()->compareTables($oldTable, $newTable);

            try {
                $this->schemaManager->alterTable($diff);
                self::fail('Expected dropping a referenced unique index to fail the foreign key check.');
            } catch (Exception) {
            }

            self::assertSame(1, (int) $this->connection->fetchOne('PRAGMA foreign_keys'));
            self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM fk_ref_parents'));
            self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM main.fk_ref_children'));
            self::assertTrue(
                $this->schemaManager->introspectTable('fk_ref_parents')->hasIndex('uq_fk_ref_parents_code'),
            );
        } finally {
            $this->connection->executeStatement('DROP TABLE IF EXISTS temp.' . $tempTable);
            $this->dropTableIfExists('fk_ref_children');
            $this->dropTableIfExists('fk_ref_parents');
        }
    }

    /** @throws Exception */
    public function testAlterTableIgnoresUnrelatedForeignKeyViolationOnReferencingTable(): void
    {
        self::assertSame(1, (int) $this->connection->fetchOne('PRAGMA foreign_keys'));

        $this->dropTableIfExists('fk_unrel_children');
        $this->dropTableIfExists('fk_unrel_parent_a');
        $this->dropTableIfExists('fk_unrel_parent_b');

        try {
            $this->connection->executeStatement(
                'CREATE TABLE fk_unrel_parent_a (id INTEGER PRIMARY KEY, code TEXT)',
            );
            $this->connection->executeStatement(
                'CREATE TABLE fk_unrel_parent_b (id INTEGER PRIMARY KEY)',
            );
            $this->connection->executeStatement(
                'CREATE TABLE fk_unrel_children ('
                . 'id INTEGER PRIMARY KEY, '
                . 'parent_a_id INTEGER REFERENCES fk_unrel_parent_a(id) ON DELETE CASCADE, '
                . 'parent_b_id INTEGER REFERENCES fk_unrel_parent_b(id))',
            );
            $this->connection->executeStatement("INSERT INTO fk_unrel_parent_a VALUES (1, 'a')");
            $this->connection->executeStatement('PRAGMA foreign_keys = OFF');
            $this->connection->executeStatement('INSERT INTO fk_unrel_children VALUES (10, 1, 999)');
            $this->connection->executeStatement('PRAGMA foreign_keys = ON');

            $oldTable = $this->schemaManager->introspectTable('fk_unrel_parent_a');
            $newTable = clone $oldTable;
            $newTable->modifyColumn('code', ['notnull' => true]);

            $diff = $this->schemaManager->createComparator()->compareTables($oldTable, $newTable);

            $this->schemaManager->alterTable($diff);

            self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM fk_unrel_children'));
            self::assertSame(1, (int) $this->connection->fetchOne('PRAGMA foreign_keys'));
            self::assertTrue(
                $this->schemaManager->introspectTable('fk_unrel_parent_a')->getColumn('code')->getNotnull(),
            );
        } finally {
            $this->connection->executeStatement('PRAGMA foreign_keys = ON');
            $this->dropTableIfExists('fk_unrel_children');
            $this->dropTableIfExists('fk_unrel_parent_a');
            $this->dropTableIfExists('fk_unrel_parent_b');
        }
    }

    /** @throws Exception */
    public function testAlterSchemaDropsReferencedParentWhenChildForeignKeyIsRemoved(): void
    {
        self::assertSame(1, (int) $this->connection->fetchOne('PRAGMA foreign_keys'));

        $this->dropTableIfExists('fk_schema_created');
        $this->dropTableIfExists('fk_schema_children');
        $this->dropTableIfExists('fk_schema_parents');

        try {
            $this->connection->executeStatement('CREATE TABLE fk_schema_parents (id INTEGER PRIMARY KEY)');
            $this->connection->executeStatement(
                'CREATE TABLE fk_schema_children ('
                . 'id INTEGER PRIMARY KEY, '
                . 'parent_id INTEGER, '
                . 'CONSTRAINT fk_schema_child_parent FOREIGN KEY (parent_id) '
                . 'REFERENCES fk_schema_parents(id) ON DELETE RESTRICT)',
            );
            $this->connection->executeStatement('INSERT INTO fk_schema_parents VALUES (1)');
            $this->connection->executeStatement('INSERT INTO fk_schema_children VALUES (10, 1)');

            $toSchema = clone $this->schemaManager->introspectSchema();
            $toSchema->dropTable('fk_schema_parents');
            $toSchema->getTable('fk_schema_children')->removeForeignKey('fk_schema_child_parent');

            $createdTable = $toSchema->createTable('fk_schema_created');
            $createdTable->addColumn('id', Types::INTEGER);
            $createdTable->setPrimaryKey(['id']);

            $this->schemaManager->migrateSchema($toSchema);

            self::assertFalse($this->schemaManager->tableExists('fk_schema_parents'));
            self::assertTrue($this->schemaManager->tableExists('fk_schema_created'));
            self::assertSame([], $this->schemaManager->listTableForeignKeys('fk_schema_children'));
            self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM fk_schema_children'));
            self::assertSame(1, (int) $this->connection->fetchOne('PRAGMA foreign_keys'));
        } finally {
            $this->dropTableIfExists('fk_schema_created');
            $this->dropTableIfExists('fk_schema_children');
            $this->dropTableIfExists('fk_schema_parents');
        }
    }

    /** @throws Exception */
    public function testAlterSchemaRollsBackAtomicallyWhenDroppingStillReferencedParent(): void
    {
        self::assertSame(1, (int) $this->connection->fetchOne('PRAGMA foreign_keys'));

        $this->dropTableIfExists('fk_atomic_created');
        $this->dropTableIfExists('fk_atomic_other');
        $this->dropTableIfExists('fk_atomic_children');
        $this->dropTableIfExists('fk_atomic_parents');

        try {
            $this->connection->executeStatement('CREATE TABLE fk_atomic_parents (id INTEGER PRIMARY KEY)');
            $this->connection->executeStatement(
                'CREATE TABLE fk_atomic_children ('
                . 'id INTEGER PRIMARY KEY, '
                . 'parent_id INTEGER REFERENCES fk_atomic_parents(id) ON DELETE RESTRICT)',
            );
            $this->connection->executeStatement('CREATE TABLE fk_atomic_other (id INTEGER PRIMARY KEY, code TEXT)');
            $this->connection->executeStatement('INSERT INTO fk_atomic_parents VALUES (1)');
            $this->connection->executeStatement('INSERT INTO fk_atomic_children VALUES (10, 1)');
            $this->connection->executeStatement("INSERT INTO fk_atomic_other VALUES (1, 'ok')");

            $toSchema = clone $this->schemaManager->introspectSchema();
            $toSchema->dropTable('fk_atomic_parents');
            $toSchema->getTable('fk_atomic_other')->modifyColumn('code', ['notnull' => true]);
            $createdTable = $toSchema->createTable('fk_atomic_created');
            $createdTable->addColumn('id', Types::INTEGER);
            $createdTable->setPrimaryKey(['id']);

            try {
                $this->schemaManager->migrateSchema($toSchema);
                self::fail('Expected dropping a still-referenced parent table to fail foreign key verification.');
            } catch (ForeignKeyConstraintViolation $e) {
                self::assertStringContainsString('fk_atomic_children', $e->getMessage());
                self::assertStringContainsString('fk_atomic_parents', $e->getMessage());
            }

            self::assertSame(1, (int) $this->connection->fetchOne('PRAGMA foreign_keys'));
            self::assertTrue($this->schemaManager->tableExists('fk_atomic_parents'));
            self::assertFalse($this->schemaManager->tableExists('fk_atomic_created'));
            self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM fk_atomic_parents'));
            self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM fk_atomic_children'));
            self::assertFalse(
                $this->schemaManager->introspectTable('fk_atomic_other')->getColumn('code')->getNotnull(),
            );
        } finally {
            $this->dropTableIfExists('fk_atomic_created');
            $this->dropTableIfExists('fk_atomic_other');
            $this->dropTableIfExists('fk_atomic_children');
            $this->dropTableIfExists('fk_atomic_parents');
        }
    }

    /** @throws Exception */
    public function testAlterTableInsideActiveTransactionPreservesTransactionState(): void
    {
        self::assertSame(1, (int) $this->connection->fetchOne('PRAGMA foreign_keys'));

        $this->dropTableIfExists('fk_tx_table');

        try {
            $this->connection->executeStatement('CREATE TABLE fk_tx_table (id INTEGER PRIMARY KEY, code TEXT)');
            $this->connection->executeStatement("INSERT INTO fk_tx_table VALUES (1, 'a')");

            $oldTable = $this->schemaManager->introspectTable('fk_tx_table');
            $newTable = clone $oldTable;
            $newTable->modifyColumn('code', ['notnull' => true]);

            $diff = $this->schemaManager->createComparator()->compareTables($oldTable, $newTable);

            $this->connection->beginTransaction();
            $this->schemaManager->alterTable($diff);

            self::assertTrue($this->connection->isTransactionActive());
            self::assertTrue(
                $this->schemaManager->introspectTable('fk_tx_table')->getColumn('code')->getNotnull(),
            );

            $this->connection->rollBack();

            self::assertFalse($this->connection->isTransactionActive());
            self::assertFalse(
                $this->schemaManager->introspectTable('fk_tx_table')->getColumn('code')->getNotnull(),
            );
            self::assertSame(1, (int) $this->connection->fetchOne('PRAGMA foreign_keys'));
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }

            $this->dropTableIfExists('fk_tx_table');
        }
    }

    public function testShorthandInForeignKeyReferenceWithMultipleColumns(): void
    {
        $this->dropTableIfExists('artist');
        $this->dropTableIfExists('track');

        $ddl = <<<'DDL'
        CREATE TABLE artist(
            artistid INTEGER,
            isrc TEXT,
            artistname TEXT,
            PRIMARY KEY (artistid, isrc)
        );

        CREATE TABLE track(
            trackid INTEGER,
            trackname TEXT,
            trackartist INTEGER REFERENCES artist
        );
        DDL;

        $this->connection->executeStatement($ddl);

        $schemaManager = $this->connection->createSchemaManager();

        $track       = $schemaManager->introspectTable('track');
        $foreignKeys = $track->getForeignKeys();
        self::assertCount(1, $foreignKeys);

        $foreignKey1 = array_shift($foreignKeys);
        self::assertNotNull($foreignKey1);
        self::assertEmpty($foreignKey1->getName());

        self::assertSame(['trackartist'], $foreignKey1->getLocalColumns());
        self::assertSame(['artistid', 'isrc'], $foreignKey1->getForeignColumns());

        $createTableTrackSql = $this->connection->getDatabasePlatform()->getCreateTableSQL($track);

        self::assertSame(
            [
                'CREATE TABLE track (trackid INTEGER DEFAULT NULL, trackname CLOB DEFAULT NULL COLLATE "BINARY",'
                . ' trackartist INTEGER DEFAULT NULL, FOREIGN KEY (trackartist) REFERENCES artist (artistid, isrc) ON'
                . ' UPDATE NO ACTION ON DELETE NO ACTION NOT DEFERRABLE INITIALLY IMMEDIATE)',
                'CREATE INDEX IDX_D6E3F8A6FB96D8BC ON track (trackartist)',
            ],
            $createTableTrackSql,
        );
    }

    public function testIntrospectPrimaryKeyAutoincrement(): void
    {
        $this->dropTableIfExists('dbal_7271_1');
        $this->dropTableIfExists('dbal_7271_2');
        $this->dropTableIfExists('dbal_7271_3');

        $ddl = <<<'DDL'
        CREATE TABLE dbal_7271_1 (
            user_id   INTEGER,
            user_name VARCHAR,
            PRIMARY KEY (user_id)
        );
        CREATE TABLE dbal_7271_2 (
            user_id       INTEGER,
            setting_name  VARCHAR,
            setting_value TEXT,
            PRIMARY KEY (user_id, setting_name)
        );
        CREATE TABLE dbal_7271_3 (
            setting_name  VARCHAR,
            setting_value VARCHAR,
            PRIMARY KEY (setting_name)
        );
        DDL;

        $this->connection->executeStatement($ddl);

        $schemaManager = $this->connection->createSchemaManager();

        $autoincrement1 = $schemaManager
            ->introspectSchema()
            ->getTable('dbal_7271_1')
            ->getColumn('user_id')
            ->getAutoincrement();

        $autoincrement2 = $schemaManager
            ->introspectSchema()
            ->getTable('dbal_7271_2')
            ->getColumn('user_id')
            ->getAutoincrement();

        $autoincrement3 = $schemaManager
            ->introspectSchema()
            ->getTable('dbal_7271_3')
            ->getColumn('setting_name')
            ->getAutoincrement();

        self::assertTrue($autoincrement1, 'Integer PKs are implicitly autoincrement');
        self::assertFalse($autoincrement2, 'Composite PKs cannot autoincrement');
        self::assertFalse($autoincrement3, 'Non-integer PKs cannot autoincrement');
    }

    public function testListTableNoSchemaEmulation(): void
    {
        $databasePlatform = $this->connection->getDatabasePlatform();
        assert($databasePlatform instanceof SQLitePlatform);

        $this->dropTableIfExists('`list_table_no_schema_emulation.test`');

        $this->connection->executeStatement(<<<'DDL'
            CREATE TABLE `list_table_no_schema_emulation.test` (
                id INTEGER,
                parent_id INTEGER,
                PRIMARY KEY (id),
                FOREIGN KEY (parent_id) REFERENCES `list_table_no_schema_emulation.test` (id)
            );
            DDL);

        $this->connection->executeStatement(<<<'DDL'
            CREATE INDEX i ON `list_table_no_schema_emulation.test` (parent_id);
            DDL);

        $customSQLiteSchemaManager = new class ($this->connection, $databasePlatform) extends SQLiteSchemaManager {
            /** @return list<array<string, mixed>> */
            public function selectTableColumnsWithSchema(): array
            {
                return $this->selectTableColumns('main', 'list_table_no_schema_emulation.test')
                    ->fetchAllAssociative();
            }

            /** @return list<array<string, mixed>> */
            public function selectIndexColumnsWithSchema(): array
            {
                return $this->selectIndexColumns('main', 'list_table_no_schema_emulation.test')
                    ->fetchAllAssociative();
            }

            /** @return list<array<string, mixed>> */
            public function selectForeignKeyColumnsWithSchema(): array
            {
                return $this->selectForeignKeyColumns('main', 'list_table_no_schema_emulation.test')
                    ->fetchAllAssociative();
            }
        };

        self::assertSame(
            [
                ['list_table_no_schema_emulation.test', 'id'],
                ['list_table_no_schema_emulation.test', 'parent_id'],
            ],
            array_map(
                static fn (array $row) => [$row['table_name'], $row['name']],
                $customSQLiteSchemaManager->selectTableColumnsWithSchema(),
            ),
        );

        self::assertSame(
            [
                ['list_table_no_schema_emulation.test', 'i'],
            ],
            array_map(
                static fn (array $row) => [$row['table_name'], $row['name']],
                $customSQLiteSchemaManager->selectIndexColumnsWithSchema(),
            ),
        );

        self::assertSame(
            [
                ['list_table_no_schema_emulation.test', 'parent_id', 'id'],
            ],
            array_map(
                static fn (array $row) => [$row['table_name'], $row['from'], $row['to']],
                $customSQLiteSchemaManager->selectForeignKeyColumnsWithSchema(),
            ),
        );
    }

    /**
     * This test duplicates {@see parent::testCommentInTable()} with the only difference that the name of the table
     * being created is quoted. It is only meant to cover the logic of parsing the SQLite CREATE TABLE statement
     * when the table name is quoted.
     *
     * Running the same test for all platforms, on the one hand, won't produce additional coverage, and on the other,
     * is not feasible due to the differences in case sensitivity depending on whether the name is quoted.
     *
     * Once all identifiers are quoted by default, this test can be removed.
     */
    public function testCommentInQuotedTable(): void
    {
        $table = Table::editor()
            ->setQuotedName('table_with_comment')
            ->setColumns(
                Column::editor()
                    ->setUnquotedName('id')
                    ->setTypeName(Types::INTEGER)
                    ->create(),
            )
            ->setComment('This is a comment')
            ->create();

        $this->dropAndCreateTable($table);

        $table = $this->schemaManager->introspectTableByUnquotedName('table_with_comment');
        self::assertSame('This is a comment', $table->getComment());
    }

    public function getExpectedDefaultSchemaName(): ?string
    {
        return null;
    }

    #[DataProvider('getDataColumnCollation')]
    public function testParseColumnCollation(string $ddl, string $columnName, ?string $expectedCollation): void
    {
        $this->dropTableIfExists('test_collation');
        $this->connection->executeStatement($ddl);

        $schemaManager = $this->connection->createSchemaManager();
        $table         = $schemaManager->introspectTableByUnquotedName('test_collation');

        self::assertSame($expectedCollation, $table->getColumn($columnName)->getCollation());
    }

    /** @return iterable<array{string, string, string}> */
    public static function getDataColumnCollation(): iterable
    {
        yield [
            <<<'DDL'
            CREATE TABLE "test_collation" ("a" text DEFAULT 'aa' COLLATE "RTRIM" NOT NULL)
            DDL,
            'a',
            'RTRIM',
        ];

        yield [
            <<<'DDL'
            CREATE TABLE "test_collation" (
                "b" text UNIQUE NOT NULL COLLATE NOCASE,
                "a" text DEFAULT 'aa' COLLATE "RTRIM" NOT NULL
            )
            DDL,
            'a',
            'RTRIM',
        ];

        yield [
            <<<'DDL'
            CREATE TABLE "test_collation" (
                "a" TEXT DEFAULT (LOWER(LTRIM(' a') || RTRIM('a '))) CHECK ("a") NOT NULL COLLATE NOCASE UNIQUE,
                "b" TEXT COLLATE RTRIM
            )
            DDL,
            'a',
            'NOCASE',
        ];

        yield [
            'CREATE TABLE "test_collation" ("a" text CHECK ("a") NOT NULL, "b" text COLLATE RTRIM)',
            'a',
            'BINARY',
        ];

        yield [
            'CREATE TABLE "test_collation" ("a""b" text COLLATE RTRIM)',
            'a"b',
            'RTRIM',
        ];

        yield [
            'CREATE TABLE "test_collation" (bb TEXT COLLATE RTRIM, b VARCHAR(42) NOT NULL COLLATE BINARY)',
            'b',
            'BINARY',
        ];

        yield [
            <<<'DDL'
            CREATE TABLE "test_collation" (
                bbb TEXT COLLATE NOCASE,
                bb TEXT COLLATE RTRIM,
                b VARCHAR(42) NOT NULL COLLATE BINARY
            )
            DDL,
            'b',
            'BINARY',
        ];

        yield [
            'CREATE TABLE "test_collation" (b VARCHAR(42) NOT NULL COLLATE BINARY, bb TEXT COLLATE RTRIM)',
            'b',
            'BINARY',
        ];

        yield [
            <<<'DDL'
            CREATE TABLE test_collation (
                id INTEGER NOT NULL,
                foo VARCHAR(255) NOT NULL,
                "bar#" VARCHAR(255) COLLATE "NOCASE" NOT NULL,
                baz VARCHAR(255) NOT NULL,
                PRIMARY KEY (id)
            )
            DDL,
            'bar#',
            'NOCASE',
        ];

        yield [
            <<<'DDL'
            CREATE TABLE test_collation (
                id INTEGER NOT NULL,
                foo VARCHAR(255) NOT NULL,
                "bar#" VARCHAR(255) NOT NULL,
                baz VARCHAR(255) NOT NULL,
                PRIMARY KEY (id)
            )
            DDL,
            'bar#',
            'BINARY',
        ];

        yield [
            <<<'DDL'
            CREATE TABLE test_collation (id INTEGER NOT NULL,
                foo VARCHAR(255) NOT NULL,
                "bar#" INTEGER NOT NULL,
                baz VARCHAR(255) COLLATE "RTRIM" NOT NULL,
                PRIMARY KEY (id)
            )
            DDL,
            'baz',
            'RTRIM',
        ];

        yield [
            <<<'DDL'
            CREATE TABLE test_collation (
                id INTEGER NOT NULL,
                foo VARCHAR(255) NOT NULL,
                "bar#" INTEGER NOT NULL,
                baz VARCHAR(255) NOT NULL,
                PRIMARY KEY (id)
            )
            DDL,
            'baz',
            'BINARY',
        ];

        yield [
            <<<'DDL'
            CREATE TABLE test_collation (id INTEGER NOT NULL,
                foo VARCHAR(255) NOT NULL,
                "bar/" VARCHAR(255) COLLATE "RTRIM" NOT NULL,
                baz VARCHAR(255) COLLATE "RTRIM" NOT NULL,
                PRIMARY KEY (id)
            )
            DDL,
            'bar/',
            'RTRIM',
        ];

        yield [
            <<<'DDL'
            CREATE TABLE test_collation (id INTEGER NOT NULL,
                foo VARCHAR(255) NOT NULL,
                "bar/" VARCHAR(255) NOT NULL,
                baz VARCHAR(255) NOT NULL,
                PRIMARY KEY (id)
            )
            DDL,
            'bar/',
            'BINARY',
        ];

        yield [
            <<<'DDL'
            CREATE TABLE test_collation (id INTEGER NOT NULL,
                foo VARCHAR(255) COLLATE "RTRIM" NOT NULL,
                "bar/" INTEGER NOT NULL,
                baz VARCHAR(255) COLLATE "RTRIM" NOT NULL,
                PRIMARY KEY (id)
            )
            DDL,
            'baz',
            'RTRIM',
        ];

        yield [
            <<<'DDL'
            CREATE TABLE test_collation (
                id INTEGER NOT NULL,
                foo VARCHAR(255) NOT NULL,
                "bar/" INTEGER NOT NULL,
                baz VARCHAR(255) NOT NULL,
                PRIMARY KEY (id)
            )
            DDL,
            'baz',
            'BINARY',
        ];
    }

    #[DataProvider('columnCommentProvider')]
    public function testParseColumnCommentFromSQL(string $ddl, string $columnName, string $expectedComment): void
    {
        $this->dropTableIfExists('test_comment');
        $this->connection->executeStatement($ddl);

        $schemaManager = $this->connection->createSchemaManager();
        $table         = $schemaManager->introspectTableByUnquotedName('test_comment');

        self::assertSame($expectedComment, $table->getColumn($columnName)->getComment());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function columnCommentProvider(): iterable
    {
        yield 'Single column with no comment' => [
            <<<'SQL'
            CREATE TABLE "test_comment" ("id" TEXT DEFAULT 'a' COLLATE RTRIM)
            SQL,
            'id',
            '',
        ];

        yield 'Single column with type comment' => [
            <<<'DDL'
            CREATE TABLE "test_comment" ("a" CLOB DEFAULT NULL COLLATE BINARY --Column a comment
            )
            DDL,
            'a',
            'Column a comment',
        ];

        yield 'Multiple similar columns with type comment 1' => [
            <<<'DDL'
            CREATE TABLE "test_comment" (
                a TEXT COLLATE RTRIM,
                "b" TEXT DEFAULT 'a' COLLATE RTRIM,
                "bb" CLOB DEFAULT NULL COLLATE BINARY --Column bb comment
            )
            DDL,
            'b',
            '',
        ];

        yield 'Multiple similar columns with type comment 2' => [
            <<<'DDL'
            CREATE TABLE "test_comment" (
                a TEXT COLLATE RTRIM, "bb" TEXT DEFAULT 'a' COLLATE RTRIM,
                "b" CLOB DEFAULT NULL COLLATE BINARY --Column b comment
            ) 
            DDL,
            'b',
            'Column b comment',
        ];

        yield 'Multiple similar columns on different lines, with type comment 1' => [
            <<<'DDL'
            CREATE TABLE "test_comment" (
                a TEXT COLLATE RTRIM,
                "b" CLOB DEFAULT NULL COLLATE BINARY, --Column b comment
                "bb" TEXT DEFAULT 'a' COLLATE RTRIM
            )
            DDL,
            'bb',
            '',
        ];

        yield 'Multiple similar columns on different lines, with type comment 2' => [
            <<<'DDL'
            CREATE TABLE "test_comment" (
                a TEXT COLLATE RTRIM,
                "bb" CLOB DEFAULT NULL COLLATE BINARY, --Column bb comment
                "b" TEXT DEFAULT 'a' COLLATE RTRIM
            )
            DDL,
            'bb',
            'Column bb comment',
        ];

        yield 'Column with numeric but no comment 1' => [
            <<<'DDL'
            CREATE TABLE "test_comment" (
                "a" NUMERIC(10, 0) NOT NULL,
                "b" CLOB NOT NULL, --Column b comment
                "c" CHAR(36) NOT NULL --Column c comment
            )
            DDL,
            'a',
            '',
        ];

        yield 'Column with numeric but no comment 2' => [
            <<<'DDL'
            CREATE TABLE "test_comment" (
                "a" NUMERIC(10, 0) NOT NULL,
                "b" CLOB NOT NULL, --Column b comment
                "c" CHAR(36) NOT NULL --Column c comment
            )
            DDL,
            'b',
            'Column b comment',
        ];

        yield 'Column with numeric but no comment 3' => [
            <<<'DDL'
            CREATE TABLE "test_comment" (
                "a" NUMERIC(10, 0) NOT NULL,
                "b" CLOB NOT NULL, --Column b comment
                "c" CHAR(36) NOT NULL --Column c comment
            )
            DDL,
            'c',
            'Column c comment',
        ];

        yield 'Column "bar", select "bar" with no comment' => [
            <<<'DDL'
            CREATE TABLE "test_comment" (
                id INTEGER NOT NULL,
                foo VARCHAR(255) NOT NULL,
                "bar" VARCHAR(255) NOT NULL,
                baz VARCHAR(255) NOT NULL,
                PRIMARY KEY(id)
            )
            DDL,
            'bar',
            '',
        ];

        yield 'Column "bar", select "bar" with type comment' => [
            <<<'DDL'
            CREATE TABLE "test_comment" (
                id INTEGER NOT NULL,
                foo VARCHAR(255) NOT NULL,
                "bar" VARCHAR(255) NOT NULL, --Column bar comment
                baz VARCHAR(255) NOT NULL, --Column baz comment
                PRIMARY KEY(id)
            )
            DDL,
            'bar',
            'Column bar comment',
        ];

        yield 'Column "bar", select "baz" with no comment' => [
            <<<'DDL'
            CREATE TABLE "test_comment" (
                id INTEGER NOT NULL,
                foo VARCHAR(255) NOT NULL,
                "bar" INTEGER NOT NULL,
                baz VARCHAR(255) NOT NULL,
                PRIMARY KEY(id)
            )
            DDL,
            'baz',
            '',
        ];

        yield 'Column "bar", select "baz" with type comment' => [
            <<<'DDL'
            CREATE TABLE "test_comment" (
                id INTEGER NOT NULL,
                foo VARCHAR(255) NOT NULL,
                "bar" INTEGER NOT NULL, --Column bar comment
                baz VARCHAR(255) NOT NULL, --Column baz comment
                PRIMARY KEY(id)
            )
            DDL,
            'baz',
            'Column baz comment',
        ];

        yield 'Column "bar#", select "bar#" with no comment' => [
            <<<'DDL'
            CREATE TABLE "test_comment" (
                id INTEGER NOT NULL,
                foo VARCHAR(255) NOT NULL,
                "bar#" VARCHAR(255) NOT NULL,
                baz VARCHAR(255) NOT NULL,
                PRIMARY KEY(id)
            )
            DDL,
            'bar#',
            '',
        ];

        yield 'Column "bar#", select "bar#" with type comment' => [
            <<<'DDL'
            CREATE TABLE "test_comment" (
                id INTEGER NOT NULL,
                foo VARCHAR(255) NOT NULL,
                "bar#" VARCHAR(255) NOT NULL, --Column bar comment
                baz VARCHAR(255) NOT NULL, --Column baz comment
                PRIMARY KEY(id)
            )
            DDL,
            'bar#',
            'Column bar comment',
        ];

        yield 'Column "bar#", select "baz" with no comment' => [
            <<<'DDL'
            CREATE TABLE "test_comment" (
                id INTEGER NOT NULL,
                foo VARCHAR(255) NOT NULL,
                "bar#" INTEGER NOT NULL,
                baz VARCHAR(255) NOT NULL,
                PRIMARY KEY(id)
            )
            DDL,
            'baz',
            '',
        ];

        yield 'Column "bar#", select "baz" with type comment' => [
            <<<'DDL'
            CREATE TABLE "test_comment" (
                id INTEGER NOT NULL,
                foo VARCHAR(255) NOT NULL,
                "bar#" INTEGER NOT NULL, --Column bar comment
                baz VARCHAR(255) NOT NULL, --Column baz comment
                PRIMARY KEY(id)
            )
            DDL,
            'baz',
            'Column baz comment',
        ];

        yield 'Column "bar/", select "bar/" with no comment' => [
            <<<'DDL'
            CREATE TABLE "test_comment" (
                id INTEGER NOT NULL,
                foo VARCHAR(255) NOT NULL,
                "bar/" VARCHAR(255) NOT NULL,
                baz VARCHAR(255) NOT NULL,
                PRIMARY KEY(id)
                )
            DDL,
            'bar/',
            '',
        ];

        yield 'Column "bar/", select "bar/" with type comment' => [
            <<<'DDL'
            CREATE TABLE "test_comment" (
                id INTEGER NOT NULL,
                foo VARCHAR(255) NOT NULL,
                "bar/" VARCHAR(255) NOT NULL, --Column bar comment
                baz VARCHAR(255) NOT NULL, --Column baz comment
                PRIMARY KEY(id)
            )
            DDL,
            'bar/',
            'Column bar comment',
        ];

        yield 'Column "bar/", select "baz" with no comment' => [
            <<<'DDL'
            CREATE TABLE "test_comment" (
                id INTEGER NOT NULL,
                foo VARCHAR(255) NOT NULL,
                "bar/" INTEGER NOT NULL,
                baz VARCHAR(255) NOT NULL,
                PRIMARY KEY(id)
            )
            DDL,
            'baz',
            '',
        ];

        yield 'Column "bar/", select "baz" with type comment' => [
            <<<'DDL'
            CREATE TABLE "test_comment" (
                id INTEGER NOT NULL,
                foo VARCHAR(255) NOT NULL,
                "bar/" INTEGER NOT NULL, --Column bar comment
                baz VARCHAR(255) NOT NULL, --Column baz comment
                PRIMARY KEY(id)
            )
            DDL,
            'baz',
            'Column baz comment',
        ];
    }
}
