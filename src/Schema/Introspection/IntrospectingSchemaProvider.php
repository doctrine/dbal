<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Schema\Introspection;

use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Exception\DerivedObjectNotAttached;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\ForeignKeyConstraintEditor;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\IndexEditor;
use Doctrine\DBAL\Schema\Introspection\MetadataProcessor\ForeignKeyConstraintColumnMetadataProcessor;
use Doctrine\DBAL\Schema\Introspection\MetadataProcessor\IndexColumnMetadataProcessor;
use Doctrine\DBAL\Schema\Introspection\MetadataProcessor\PrimaryKeyConstraintColumnMetadataProcessor;
use Doctrine\DBAL\Schema\Introspection\MetadataProcessor\SequenceMetadataProcessor;
use Doctrine\DBAL\Schema\Introspection\MetadataProcessor\UniqueConstraintColumnMetadataProcessor;
use Doctrine\DBAL\Schema\Introspection\MetadataProcessor\ViewMetadataProcessor;
use Doctrine\DBAL\Schema\Metadata\ForeignKeyConstraintColumnMetadataRow;
use Doctrine\DBAL\Schema\Metadata\MetadataProvider;
use Doctrine\DBAL\Schema\Metadata\UniqueConstraintColumnMetadataRow;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\ObjectOrigin;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\PrimaryKeyConstraintEditor;
use Doctrine\DBAL\Schema\SchemaProvider;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Schema\TableConfiguration;
use Doctrine\DBAL\Schema\UniqueConstraint;
use Doctrine\DBAL\Schema\UniqueConstraintEditor;
use Override;

use function array_map;
use function array_values;
use function assert;
use function in_array;

/**
 * Provides access to the database schema obtained by introspection.
 *
 * If the underlying database platform supports schemas, and the object is located in the current schema, the schema
 * name will be omitted to match the behavior of the platforms that do not support schemas.
 *
 * @internal Should be used only by {@link AbstractSchemaManager}.
 */
final readonly class IntrospectingSchemaProvider implements SchemaProvider
{
    /**
     * The value representing the <code>NULL</code> schema key in results grouped by schema name.
     *
     * The value should be a valid array key but, ideally, not a valid schema name, so an empty string looks like a
     * perfect fit.
     */
    private const string NULL_SCHEMA_KEY = '';

    /** @param ?non-empty-string $currentSchemaName */
    public function __construct(
        private MetadataProvider $metadataProvider,
        private ?string $currentSchemaName,
        private TableConfiguration $tableConfiguration,
    ) {
    }

    #[Override]
    public function getAllDatabaseNames(): array
    {
        $databaseNames = [];

        foreach ($this->metadataProvider->getAllDatabaseNames() as $row) {
            $databaseNames[] = UnqualifiedName::quoted($row->getDatabaseName());
        }

        return $databaseNames;
    }

    #[Override]
    public function getAllSchemaNames(): array
    {
        $schemaNames = [];

        foreach ($this->metadataProvider->getAllSchemaNames() as $row) {
            $schemaNames[] = UnqualifiedName::quoted($row->getSchemaName());
        }

        return $schemaNames;
    }

    #[Override]
    public function getAllTables(): array
    {
        $tableColumnsByTable          = $this->getColumnsForAllTables();
        $indexesByTable               = $this->getIndexEditorsForAllTables();
        $primaryKeyConstraintsByTable = $this->getPrimaryKeyConstraintsForAllTables();
        $uniqueConstraintsByTable     = $this->getUniqueConstraintsForAllTables();
        $foreignKeyConstraintsByTable = $this->getForeignKeyConstraintsForAllTables();
        $tableOptionsByTable          = $this->getOptionsForAllTables();

        $tables = [];

        foreach ($tableColumnsByTable as $schemaNameKey => $schemaTables) {
            if ($schemaNameKey !== self::NULL_SCHEMA_KEY && $schemaNameKey !== $this->currentSchemaName) {
                $schemaName = $schemaNameKey;
            } else {
                $schemaName = null;
            }

            foreach ($schemaTables as $unqualifiedName => $tableColumns) {
                $name = OptionallyQualifiedName::quoted($unqualifiedName, $schemaName);

                $editor = Table::editor()
                    ->setName($name)
                    ->setColumns(...$tableColumns);

                [$indexes, $primaryKeyConstraint, $uniqueConstraints] = $this->createIndexesAndConstraints(
                    $name,
                    $indexesByTable[$schemaNameKey][$unqualifiedName] ?? [],
                    $primaryKeyConstraintsByTable[$schemaNameKey][$unqualifiedName] ?? null,
                    $uniqueConstraintsByTable[$schemaNameKey][$unqualifiedName] ?? [],
                );

                $editor
                    ->setIndexes(...$indexes)
                    ->setPrimaryKeyConstraint($primaryKeyConstraint)
                    ->setUniqueConstraints(...$uniqueConstraints);

                if (isset($foreignKeyConstraintsByTable[$schemaNameKey][$unqualifiedName])) {
                    $editor->setForeignKeyConstraints(
                        ...$foreignKeyConstraintsByTable[$schemaNameKey][$unqualifiedName],
                    );
                }

                if (isset($tableOptionsByTable[$schemaNameKey][$unqualifiedName])) {
                    $editor->setOptions($tableOptionsByTable[$schemaNameKey][$unqualifiedName]);
                }

                $tables[] = $editor
                    ->setConfiguration($this->tableConfiguration)
                    ->create();
            }
        }

        return $tables;
    }

    /**
     * Creates the indexes and constraints of a table, attached to each other. The returned indexes and unique
     * constraints are the declared ones. Each derived object is attached to the object it belongs to.
     *
     * @param array<non-empty-string, IndexEditor>                 $indexEditors                     By index name.
     * @param ?IntrospectedConstraint<PrimaryKeyConstraintEditor>  $introspectedPrimaryKeyConstraint
     * @param list<IntrospectedConstraint<UniqueConstraintEditor>> $introspectedUniqueConstraints
     *
     * @return array{list<Index>, ?PrimaryKeyConstraint, list<UniqueConstraint>}
     *
     * @throws DerivedObjectNotAttached If a derived object cannot be attached.
     */
    private function createIndexesAndConstraints(
        OptionallyQualifiedName $tableName,
        array $indexEditors,
        ?IntrospectedConstraint $introspectedPrimaryKeyConstraint,
        array $introspectedUniqueConstraints,
    ): array {
        $declaredUniqueConstraints = [];

        foreach ($introspectedUniqueConstraints as $introspectedUniqueConstraint) {
            match ($introspectedUniqueConstraint->getOrigin()) {
                ObjectOrigin::DECLARED => $declaredUniqueConstraints[] = $introspectedUniqueConstraint,
                ObjectOrigin::DERIVED => $this->attachDerivedUniqueConstraint(
                    $tableName,
                    $indexEditors,
                    $introspectedUniqueConstraint,
                ),
            };
        }

        $indexes        = array_map(static fn (IndexEditor $editor): Index => $editor->create(), $indexEditors);
        $backingIndexes = [];

        $primaryKeyConstraint = null;

        if ($introspectedPrimaryKeyConstraint !== null) {
            $editor           = $introspectedPrimaryKeyConstraint->getEditor();
            $backingIndexName = $introspectedPrimaryKeyConstraint->getBackingIndexName();

            if ($backingIndexName !== null) {
                assert(isset($indexes[$backingIndexName]));

                $backingIndexes[] = $indexes[$backingIndexName];
                $editor->setBackingIndex($indexes[$backingIndexName]);

                // For backward compatibility, remove the index that backs the primary key.
                unset($indexes[$backingIndexName]);
            }

            $primaryKeyConstraint = $editor->create();
        }

        $uniqueConstraints = [];

        foreach ($declaredUniqueConstraints as $introspectedUniqueConstraint) {
            $editor           = $introspectedUniqueConstraint->getEditor();
            $backingIndexName = $introspectedUniqueConstraint->getBackingIndexName();

            if ($backingIndexName !== null) {
                assert(isset($indexes[$backingIndexName]));

                $backingIndexes[] = $indexes[$backingIndexName];
                $editor->setBackingIndex($indexes[$backingIndexName]);
            }

            $uniqueConstraints[] = $editor->create();
        }

        $declaredIndexes = [];

        foreach ($indexes as $index) {
            match ($index->getOrigin()) {
                ObjectOrigin::DECLARED => $declaredIndexes[] = $index,
                ObjectOrigin::DERIVED => in_array($index, $backingIndexes, true)
                    || throw DerivedObjectNotAttached::fromIndex($tableName, $index->getObjectName()),
            };
        }

        return [$declaredIndexes, $primaryKeyConstraint, $uniqueConstraints];
    }

    /**
     * Attaches a derived unique constraint to the index that its row names.
     *
     * @param array<non-empty-string, IndexEditor>           $indexEditors                 By index name.
     * @param IntrospectedConstraint<UniqueConstraintEditor> $introspectedUniqueConstraint
     *
     * @throws DerivedObjectNotAttached If introspection reports no such index.
     */
    private function attachDerivedUniqueConstraint(
        OptionallyQualifiedName $tableName,
        array $indexEditors,
        IntrospectedConstraint $introspectedUniqueConstraint,
    ): void {
        $derivedUniqueConstraint = $introspectedUniqueConstraint->getEditor()->create();
        $backingIndexName        = $introspectedUniqueConstraint->getBackingIndexName();

        if ($backingIndexName === null || ! isset($indexEditors[$backingIndexName])) {
            throw DerivedObjectNotAttached::fromUniqueConstraint(
                $tableName,
                $derivedUniqueConstraint->getObjectName(),
            );
        }

        $indexEditors[$backingIndexName]->setDerivedUniqueConstraint($derivedUniqueConstraint);
    }

    #[Override]
    public function getTable(?string $schemaName, string $tableName): ?Table
    {
        $columns = $this->getColumnsForTable($schemaName, $tableName);

        if ($columns === []) {
            return null;
        }

        $name = OptionallyQualifiedName::quoted($tableName, $schemaName);

        [$indexes, $primaryKeyConstraint, $uniqueConstraints] = $this->createIndexesAndConstraints(
            $name,
            $this->getIndexEditorsForTable($schemaName, $tableName),
            $this->getIntrospectedPrimaryKeyConstraintForTable($schemaName, $tableName),
            $this->getIntrospectedUniqueConstraintsForTable($schemaName, $tableName),
        );

        $editor = Table::editor()
            ->setName($name)
            ->setColumns(...$columns)
            ->setIndexes(...$indexes)
            ->setPrimaryKeyConstraint($primaryKeyConstraint)
            ->setUniqueConstraints(...$uniqueConstraints)
            ->setForeignKeyConstraints(...$this->getForeignKeyConstraintsForTable($schemaName, $tableName));

        $options = $this->getOptionsForTable($schemaName, $tableName);

        if ($options !== null) {
            $editor->setOptions($options);
        }

        return $editor->create();
    }

    #[Override]
    public function getAllTableNames(): array
    {
        $tableNames = [];

        foreach ($this->metadataProvider->getAllTableNames() as $row) {
            $schemaName = $row->getSchemaName();
            $tableName  = $row->getTableName();

            if ($schemaName === $this->currentSchemaName) {
                $schemaName = null;
            }

            $tableNames[] = OptionallyQualifiedName::quoted($tableName, $schemaName);
        }

        return $tableNames;
    }

    #[Override]
    public function getColumnsForTable(?string $schemaName, string $tableName): array
    {
        $columns = [];

        foreach ($this->metadataProvider->getTableColumnsForTable($schemaName, $tableName) as $row) {
            $columns[] = $row->getColumn();
        }

        return $columns;
    }

    /**
     * Returns columns of all tables, grouped by schema and table.
     *
     * If the underlying database does not support schemas, the schema key will be {@link NULL_SCHEMA_KEY}.
     *
     * @return array<string, array<non-empty-string, list<Column>>>
     *
     * @throws Exception
     */
    private function getColumnsForAllTables(): array
    {
        $columns = [];

        foreach ($this->metadataProvider->getTableColumnsForAllTables() as $row) {
            $schemaName = $row->getSchemaName() ?? self::NULL_SCHEMA_KEY;
            $tableName  = $row->getTableName();

            $columns[$schemaName][$tableName][] = $row->getColumn();
        }

        return $columns;
    }

    #[Override]
    public function getIndexesForTable(?string $schemaName, string $tableName): array
    {
        $editors = $this->getIndexEditorsForTable($schemaName, $tableName);

        $backingIndexName = $this->getIntrospectedPrimaryKeyConstraintForTable($schemaName, $tableName)
            ?->getBackingIndexName();

        // For backward compatibility, remove the index that backs the primary key.
        if ($backingIndexName !== null) {
            unset($editors[$backingIndexName]);
        }

        return array_map(
            static fn (IndexEditor $e): Index => $e->create(),
            array_values($editors),
        );
    }

    /**
     * @param ?non-empty-string $schemaName
     * @param non-empty-string  $tableName
     *
     * @return array<non-empty-string, IndexEditor>
     *
     * @throws Exception
     */
    private function getIndexEditorsForTable(?string $schemaName, string $tableName): array
    {
        $editors   = [];
        $processor = new IndexColumnMetadataProcessor();

        foreach ($this->metadataProvider->getIndexColumnsForTable($schemaName, $tableName) as $row) {
            $indexName = $row->getIndexName();

            if (! isset($editors[$indexName])) {
                $editors[$indexName] = $processor->initializeEditor($row);
            }

            $processor->applyRow($editors[$indexName], $row);
        }

        return $editors;
    }

    /**
     * Returns index editors for all tables, grouped by schema and table, and keyed by index name.
     *
     * If the underlying database does not support schemas, the schema key will be {@link NULL_SCHEMA_KEY}.
     *
     * @return array<string, array<non-empty-string, array<non-empty-string, IndexEditor>>>
     *
     * @throws Exception
     */
    private function getIndexEditorsForAllTables(): array
    {
        $editors   = [];
        $processor = new IndexColumnMetadataProcessor();

        foreach ($this->metadataProvider->getIndexColumnsForAllTables() as $row) {
            $schemaName = $row->getSchemaName() ?? self::NULL_SCHEMA_KEY;
            $tableName  = $row->getTableName();
            $indexName  = $row->getIndexName();

            if (! isset($editors[$schemaName][$tableName][$indexName])) {
                $editors[$schemaName][$tableName][$indexName] = $processor->initializeEditor($row);
            }

            $processor->applyRow($editors[$schemaName][$tableName][$indexName], $row);
        }

        return $editors;
    }

    #[Override]
    public function getPrimaryKeyConstraintForTable(?string $schemaName, string $tableName): ?PrimaryKeyConstraint
    {
        return $this->getIntrospectedPrimaryKeyConstraintForTable($schemaName, $tableName)
            ?->getEditor()
            ->create();
    }

    /**
     * @param ?non-empty-string $schemaName
     * @param non-empty-string  $tableName
     *
     * @return ?IntrospectedConstraint<PrimaryKeyConstraintEditor>
     *
     * @throws Exception
     */
    private function getIntrospectedPrimaryKeyConstraintForTable(
        ?string $schemaName,
        string $tableName,
    ): ?IntrospectedConstraint {
        $constraint = null;
        $processor  = new PrimaryKeyConstraintColumnMetadataProcessor();

        foreach ($this->metadataProvider->getPrimaryKeyConstraintColumnsForTable($schemaName, $tableName) as $row) {
            $constraint ??= new IntrospectedConstraint(
                $processor->initializeEditor($row),
                $row->getBackingIndexName(),
                ObjectOrigin::DECLARED,
            );

            $processor->applyRow($constraint->getEditor(), $row);
        }

        return $constraint;
    }

    /**
     * Returns the primary key constraints for all tables, grouped by schema and table.
     *
     * If the underlying database does not support schemas, the schema key will be {@link NULL_SCHEMA_KEY}.
     *
     * @return array<string, array<non-empty-string, IntrospectedConstraint<PrimaryKeyConstraintEditor>>>
     *
     * @throws Exception
     */
    private function getPrimaryKeyConstraintsForAllTables(): array
    {
        $editors   = [];
        $processor = new PrimaryKeyConstraintColumnMetadataProcessor();

        foreach ($this->metadataProvider->getPrimaryKeyConstraintColumnsForAllTables() as $row) {
            $schemaName = $row->getSchemaName() ?? self::NULL_SCHEMA_KEY;
            $tableName  = $row->getTableName();

            if (! isset($editors[$schemaName][$tableName])) {
                $editors[$schemaName][$tableName] = new IntrospectedConstraint(
                    $processor->initializeEditor($row),
                    $row->getBackingIndexName(),
                    ObjectOrigin::DECLARED,
                );
            }

            $processor->applyRow($editors[$schemaName][$tableName]->getEditor(), $row);
        }

        return $editors;
    }

    #[Override]
    public function getUniqueConstraintsForTable(?string $schemaName, string $tableName): array
    {
        return array_map(
            static fn (IntrospectedConstraint $constraint): UniqueConstraint => $constraint->getEditor()->create(),
            $this->getIntrospectedUniqueConstraintsForTable($schemaName, $tableName),
        );
    }

    /**
     * @param ?non-empty-string $schemaName
     * @param non-empty-string  $tableName
     *
     * @return list<IntrospectedConstraint<UniqueConstraintEditor>>
     *
     * @throws Exception
     */
    private function getIntrospectedUniqueConstraintsForTable(?string $schemaName, string $tableName): array
    {
        $constraints = [];
        $processor   = new UniqueConstraintColumnMetadataProcessor();

        foreach ($this->metadataProvider->getUniqueConstraintColumnsForTable($schemaName, $tableName) as $row) {
            $id = $row->getId();

            if (! isset($constraints[$id])) {
                $constraints[$id] = new IntrospectedConstraint(
                    $processor->initializeEditor($row),
                    $row->getBackingIndexName(),
                    $row->getOrigin(),
                );
            }

            $processor->applyRow($constraints[$id]->getEditor(), $row);
        }

        return array_values($constraints);
    }

    /**
     * Returns the unique constraints, grouped by schema and table.
     *
     * If the underlying database does not support schemas, the schema key will be {@link NULL_SCHEMA_KEY}.
     *
     * @return array<string, array<non-empty-string, list<IntrospectedConstraint<UniqueConstraintEditor>>>>
     *
     * @throws Exception
     */
    private function getUniqueConstraintsForAllTables(): array
    {
        $processor = new UniqueConstraintColumnMetadataProcessor();

        return $this->groupByTable(
            static fn (UniqueConstraintColumnMetadataRow $row): int|string => $row->getId(),
            static fn (UniqueConstraintColumnMetadataRow $row): IntrospectedConstraint => new IntrospectedConstraint(
                $processor->initializeEditor($row),
                $row->getBackingIndexName(),
                $row->getOrigin(),
            ),
            static function (
                IntrospectedConstraint $constraint,
                UniqueConstraintColumnMetadataRow $row,
            ) use ($processor): void {
                $processor->applyRow($constraint->getEditor(), $row);
            },
            static fn (IntrospectedConstraint $constraint): IntrospectedConstraint => $constraint,
            $this->metadataProvider->getUniqueConstraintColumnsForAllTables(),
        );
    }

    #[Override]
    public function getForeignKeyConstraintsForTable(?string $schemaName, string $tableName): array
    {
        $editors   = [];
        $processor = new ForeignKeyConstraintColumnMetadataProcessor($this->currentSchemaName);

        foreach ($this->metadataProvider->getForeignKeyConstraintColumnsForTable($schemaName, $tableName) as $row) {
            $id = $row->getId();

            if (! isset($editors[$id])) {
                $editors[$id] = $processor->initializeEditor($row);
            }

            $processor->applyRow($editors[$id], $row);
        }

        return array_map(
            static fn (ForeignKeyConstraintEditor $e): ForeignKeyConstraint => $e->create(),
            array_values($editors),
        );
    }

    /**
     * Returns the foreign key constraints, grouped by schema and table.
     *
     * If the underlying database does not support schemas, the schema key will be {@link NULL_SCHEMA_KEY}.
     *
     * @return array<string, array<non-empty-string, list<ForeignKeyConstraint>>>
     *
     * @throws Exception
     */
    private function getForeignKeyConstraintsForAllTables(): array
    {
        $processor = new ForeignKeyConstraintColumnMetadataProcessor($this->currentSchemaName);

        return $this->groupByTable(
            static fn (ForeignKeyConstraintColumnMetadataRow $row): int|string => $row->getId(),
            $processor->initializeEditor(...),
            $processor->applyRow(...),
            static fn (ForeignKeyConstraintEditor $editor): ForeignKeyConstraint => $editor->create(),
            $this->metadataProvider->getForeignKeyConstraintColumnsForAllTables(),
        );
    }

    /**
     * Groups rows by schema and table, builds one editor per grouping key, and creates the objects.
     *
     * If the underlying database does not support schemas, the schema key will be {@link NULL_SCHEMA_KEY}.
     *
     * @param callable(R): (int|string) $getKey
     * @param callable(R): E            $initializeEditor
     * @param callable(E, R): void      $applyRow
     * @param callable(E): T            $create
     * @param iterable<R>               $rows
     *
     * @return array<string, array<non-empty-string, list<T>>>
     *
     * @template R of ForeignKeyConstraintColumnMetadataRow|UniqueConstraintColumnMetadataRow
     * @template E of object
     * @template T of object
     */
    private function groupByTable(
        callable $getKey,
        callable $initializeEditor,
        callable $applyRow,
        callable $create,
        iterable $rows,
    ): array {
        $editors = [];

        foreach ($rows as $row) {
            $schemaName = $row->getSchemaName() ?? self::NULL_SCHEMA_KEY;
            $tableName  = $row->getTableName();
            $key        = $getKey($row);

            if (! isset($editors[$schemaName][$tableName][$key])) {
                $editors[$schemaName][$tableName][$key] = $initializeEditor($row);
            }

            $applyRow($editors[$schemaName][$tableName][$key], $row);
        }

        return array_map(
            static fn (array $tables): array => array_map(
                static fn (array $editors): array => array_map($create, array_values($editors)),
                $tables,
            ),
            $editors,
        );
    }

    #[Override]
    public function getOptionsForTable(?string $schemaName, string $tableName): ?array
    {
        foreach ($this->metadataProvider->getTableOptionsForTable($schemaName, $tableName) as $row) {
            return $row->getOptions();
        }

        return null;
    }

    /**
     * Returns options for all tables, grouped by schema and table.
     *
     * If the underlying database does not support schemas, the schema key will be {@link NULL_SCHEMA_KEY}.
     *
     * @return array<string, array<non-empty-string, array<non-empty-string, mixed>>>
     *
     * @throws Exception
     */
    private function getOptionsForAllTables(): array
    {
        $options = [];

        foreach ($this->metadataProvider->getTableOptionsForAllTables() as $row) {
            $schemaName = $row->getSchemaName() ?? self::NULL_SCHEMA_KEY;
            $tableName  = $row->getTableName();

            $options[$schemaName][$tableName] = $row->getOptions();
        }

        return $options;
    }

    #[Override]
    public function getAllViews(): array
    {
        $processor = new ViewMetadataProcessor();
        $views     = [];

        foreach ($this->metadataProvider->getAllViews() as $row) {
            $views[] = $processor->createObject($row);
        }

        return $views;
    }

    #[Override]
    public function getAllSequences(): array
    {
        $processor = new SequenceMetadataProcessor();
        $sequences = [];

        foreach ($this->metadataProvider->getAllSequences() as $row) {
            $sequences[] = $processor->createObject($row);
        }

        return $sequences;
    }
}
