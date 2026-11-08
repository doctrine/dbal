<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Schema\Introspection\MetadataProcessor;

use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\IndexEditor;
use Doctrine\DBAL\Schema\Metadata\IndexColumnMetadataRow;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;

/**
 * Combines multiple {@see IndexColumnMetadataRow}s into an {@see Index}.
 *
 * @internal Should be used only by {@link IntrospectingSchemaProvider}.
 */
final readonly class IndexColumnMetadataProcessor
{
    public function initializeEditor(IndexColumnMetadataRow $row): IndexEditor
    {
        return Index::editor()
            ->setName(
                UnqualifiedName::quoted($row->getIndexName()),
            )
            ->setType($row->getType())
            ->setIsClustered($row->isClustered())
            ->setPredicate($row->getPredicate())
            ->setOrigin($row->getOrigin())
            ->setMethod($row->getMethod());
    }

    public function applyRow(IndexEditor $editor, IndexColumnMetadataRow $row): void
    {
        $editor->addQuotedColumnName($row->getColumnName(), $row->getColumnLength(), $row->getColumnOptions());
    }
}
