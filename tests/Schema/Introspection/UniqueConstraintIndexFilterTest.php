<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Schema\Introspection;

use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\Introspection\UniqueConstraintIndexFilter;
use Doctrine\DBAL\Schema\UniqueConstraint;
use PHPUnit\Framework\TestCase;

final class UniqueConstraintIndexFilterTest extends TestCase
{
    public function testOnlyMatchingBackingIndexesAreFiltered(): void
    {
        $constraint = UniqueConstraint::editor()
            ->setUnquotedName('uq_example')
            ->setUnquotedColumnNames('constrained_column')
            ->create();

        $backingIndex = Index::editor()
            ->setUnquotedName('uq_example')
            ->setUnquotedColumnNames('constrained_column')
            ->setType(IndexType::UNIQUE)
            ->create();

        $independentIndex = Index::editor()
            ->setUnquotedName('uq_example')
            ->setUnquotedColumnNames('other_column')
            ->setType(IndexType::UNIQUE)
            ->create();

        self::assertSame(
            [$independentIndex],
            UniqueConstraintIndexFilter::filter([$backingIndex, $independentIndex], [$constraint]),
        );
    }
}
