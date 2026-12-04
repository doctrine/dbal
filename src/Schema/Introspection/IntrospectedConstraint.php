<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Schema\Introspection;

use Doctrine\DBAL\Schema\ObjectOrigin;
use Doctrine\DBAL\Schema\PrimaryKeyConstraintEditor;
use Doctrine\DBAL\Schema\UniqueConstraintEditor;

/**
 * Holds the editor of an introspected constraint, the origin of the constraint and the name of the index that backs it.
 *
 * @internal Should be used only by {@link IntrospectingSchemaProvider}.
 *
 * @template E of PrimaryKeyConstraintEditor|UniqueConstraintEditor
 */
final readonly class IntrospectedConstraint
{
    /**
     * @param E                 $editor
     * @param ?non-empty-string $backingIndexName
     */
    public function __construct(
        private PrimaryKeyConstraintEditor|UniqueConstraintEditor $editor,
        private ?string $backingIndexName,
        private ObjectOrigin $origin,
    ) {
    }

    /** @return E */
    public function getEditor(): PrimaryKeyConstraintEditor|UniqueConstraintEditor
    {
        return $this->editor;
    }

    /** @return ?non-empty-string */
    public function getBackingIndexName(): ?string
    {
        return $this->backingIndexName;
    }

    public function getOrigin(): ObjectOrigin
    {
        return $this->origin;
    }
}
