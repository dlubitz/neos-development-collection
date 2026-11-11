<?php

declare(strict_types=1);

namespace Neos\ContentGraph\DoctrineDbalAdapter\Domain\Projection\Feature;

use Doctrine\DBAL\Exception as DBALException;
use Neos\ContentGraph\DoctrineDbalAdapter\Domain\Projection\ContentStreamLayers;
use Neos\ContentGraph\DoctrineDbalAdapter\Domain\Projection\HierarchyRelation;
use Neos\ContentGraph\DoctrineDbalAdapter\Domain\Projection\NodeRelationAnchorPoint;
use Neos\ContentGraph\DoctrineDbalAdapter\Domain\Projection\NodeSortPath;
use Neos\ContentGraph\DoctrineDbalAdapter\Domain\Projection\TagSets;
use Neos\ContentGraph\DoctrineDbalAdapter\HierarchyRelationSubquery;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePointSet;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Dto\SubtreeTag;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Dbal\Query\StaticWhereCondition;

/**
 * The subtree tagging projection feature trait
 *
 * Every hierarchy relation references its full set of subtree tags (explicit and inherited) via `tagsetid`, see
 * {@see TagSets}. Changing tags of a subtree means remapping the tag set ids of the relations in the subtree's
 * sort path range ({@see NodeSortPath::rangeStart()} / {@see NodeSortPath::rangeEnd()}) with one flat statement
 * per dimension space point. Only relations whose tag set id changes are written (or copied into the write layer).
 *
 * @internal
 */
trait SubtreeTagging
{
    private function addSubtreeTag(ContentStreamLayers $contentStreamLayers, NodeAggregateId $nodeAggregateId, DimensionSpacePointSet $affectedDimensionSpacePoints, SubtreeTag $tag): void
    {
        foreach ($this->findTaggedHierarchyRelations($contentStreamLayers, $nodeAggregateId, $affectedDimensionSpacePoints) as $hierarchyRelation) {
            // descendants inherit the tag, unless they already have it
            $this->addInheritedTagInRange($contentStreamLayers, $hierarchyRelation->dimensionSpacePoint, $hierarchyRelation->sortPath, $tag);
            // the node itself gets the tag explicitly
            $this->assignTagSetId(
                $contentStreamLayers,
                $hierarchyRelation,
                $this->tagSets->withExplicit($hierarchyRelation->tagSetId, $tag)
            );
        }
    }

    private function removeSubtreeTag(ContentStreamLayers $contentStreamLayers, NodeAggregateId $nodeAggregateId, DimensionSpacePointSet $affectedDimensionSpacePoints, SubtreeTag $tag): void
    {
        foreach ($this->findTaggedHierarchyRelations($contentStreamLayers, $nodeAggregateId, $affectedDimensionSpacePoints) as $hierarchyRelation) {
            $dimensionSpacePoint = $hierarchyRelation->dimensionSpacePoint;
            $parentTagSetId = $this->tagSetIdForHierarchyRelation($contentStreamLayers, $hierarchyRelation->parentNodeAnchor, $dimensionSpacePoint);

            if ($this->tagSets->contains($parentTagSetId, $tag)) {
                // the tag is still inherited from the parent: only the node itself changes from explicit to inherited
                $this->assignTagSetId(
                    $contentStreamLayers,
                    $hierarchyRelation,
                    $this->tagSets->withExplicitAsInherited($hierarchyRelation->tagSetId, $tag)
                );
                continue;
            }

            // descendants lose the inherited tag; explicitly tagged descendants keep theirs ...
            $this->remapTagSetsInRange(
                $contentStreamLayers,
                $dimensionSpacePoint,
                $hierarchyRelation->sortPath,
                fn (int $tagSetId) => $this->tagSets->withoutInherited($tagSetId, $tag)
            );
            $this->assignTagSetId(
                $contentStreamLayers,
                $hierarchyRelation,
                $this->tagSets->withoutExplicit($hierarchyRelation->tagSetId, $tag)
            );
            // ... and their descendants must inherit it again
            $this->restoreInheritedTagBelowExplicitlyTaggedDescendants($contentStreamLayers, $dimensionSpacePoint, $hierarchyRelation->sortPath, $tag);
        }
    }

    /**
     * Assigns the tag set to the given relation, in place if it already lives in the write layer, otherwise it is copied up.
     */
    private function assignTagSetId(ContentStreamLayers $contentStreamLayers, HierarchyRelation $hierarchyRelation, int $tagSetId): void
    {
        if ($hierarchyRelation->tagSetId === $tagSetId) {
            return;
        }
        if ($contentStreamLayers->getWriteLayer()->equals($hierarchyRelation->contentStreamLayer)) {
            $hierarchyRelation->assignNewTagSetId($tagSetId, $this->dbal, $this->tableNames);
            return;
        }
        // The relation lives in a shared lower layer, which must stay immutable, so copy it up into the write layer
        $hierarchyRelation
            ->with(contentStreamLayer: $contentStreamLayers->getWriteLayer(), tagSetId: $tagSetId)
            ->addToDatabase($this->dbal, $this->tableNames);
    }

    /**
     * Determines how the tag sets of a node moved to a new parent and of its descendants change.
     *
     * - added: tags of the new parent (explicit or inherited) the moved node does not have at all; they become inherited
     * - removed: tags the moved node only inherited (from its old parent) which the new parent does not have
     *
     * Explicit tags of the moved node and its descendants never change. Returns null if nothing changes, which is the
     * common case of moving between parents with the same tags.
     *
     * After applying the mapping to the moved subtree, {@see restoreInheritedTagBelowExplicitlyTaggedDescendants()}
     * must be applied for each removed tag.
     *
     * @return array{\Closure(int): int, list<SubtreeTag>}|null the tag set id mapping and the removed tags
     */
    private function determineTagSetIdMappingForMove(int $movedTagSetId, int $newParentTagSetId): ?array
    {
        $addedTags = array_values(array_filter(
            $this->tagSets->allTags($newParentTagSetId),
            fn (SubtreeTag $tag) => !$this->tagSets->contains($movedTagSetId, $tag)
        ));
        $removedTags = array_values(array_filter(
            $this->tagSets->inheritedTags($movedTagSetId),
            fn (SubtreeTag $tag) => !$this->tagSets->contains($newParentTagSetId, $tag)
        ));
        if ($addedTags === [] && $removedTags === []) {
            return null;
        }
        $mapTagSetId = function (int $tagSetId) use ($addedTags, $removedTags): int {
            foreach ($removedTags as $removedTag) {
                $tagSetId = $this->tagSets->withoutInherited($tagSetId, $removedTag);
            }
            foreach ($addedTags as $addedTag) {
                $tagSetId = $this->tagSets->withInherited($tagSetId, $addedTag);
            }
            return $tagSetId;
        };
        return [$mapTagSetId, $removedTags];
    }

    /**
     * Adds the tag as inherited to all descendants of $sortPath which don't have it yet
     */
    private function addInheritedTagInRange(ContentStreamLayers $contentStreamLayers, DimensionSpacePoint $dimensionSpacePoint, NodeSortPath $sortPath, SubtreeTag $tag): void
    {
        $this->remapTagSetsInRange(
            $contentStreamLayers,
            $dimensionSpacePoint,
            $sortPath,
            fn (int $tagSetId) => $this->tagSets->withInherited($tagSetId, $tag)
        );
    }

    /**
     * After an inherited tag was removed from a subtree, explicitly tagged descendants still have the tag and their
     * descendants must inherit it again. Only the outermost explicitly tagged descendants need to be handled,
     * their range covers all nested ones.
     */
    private function restoreInheritedTagBelowExplicitlyTaggedDescendants(ContentStreamLayers $contentStreamLayers, DimensionSpacePoint $dimensionSpacePoint, NodeSortPath $sortPath, SubtreeTag $tag): void
    {
        $explicitTagSetIds = $this->tagSets->idsContainingExplicit($tag);
        if ($explicitTagSetIds === []) {
            return;
        }
        $hierarchyRelationQuery = $this->hierarchyRelationQueryForRange(
            $contentStreamLayers,
            $dimensionSpacePoint,
            'h.tagsetid IN (' . implode(',', array_map('intval', $explicitTagSetIds)) . ')'
        );
        $explicitlyTaggedSortPathsStatement = <<<SQL
            SELECT h.sortpath FROM {$hierarchyRelationQuery->toSql()} h ORDER BY h.sortpath
            SQL;
        try {
            $explicitlyTaggedSortPaths = $this->dbal->fetchFirstColumn($explicitlyTaggedSortPathsStatement, [
                ...self::rangeParameters($sortPath),
                ...$hierarchyRelationQuery->getParameters()->toDbalValues(),
            ], [
                ...$hierarchyRelationQuery->getParameters()->toDbalTypes(),
            ]);
        } catch (DBALException $e) {
            throw new \RuntimeException(sprintf('Failed to load explicitly tagged descendants of "%s" with tag "%s": %s', $sortPath->value, $tag->value, $e->getMessage()), 1794399301, $e);
        }

        /** @var NodeSortPath|null $outermostSortPath */
        $outermostSortPath = null;
        foreach ($explicitlyTaggedSortPaths as $explicitlyTaggedSortPath) {
            $explicitlyTaggedSortPath = NodeSortPath::fromString((string)$explicitlyTaggedSortPath);
            // ordered by sort path, so nested paths directly follow their outermost ancestor
            if ($outermostSortPath !== null && str_starts_with($explicitlyTaggedSortPath->value, $outermostSortPath->rangeStart())) {
                continue;
            }
            $outermostSortPath = $explicitlyTaggedSortPath;
            $this->addInheritedTagInRange($contentStreamLayers, $dimensionSpacePoint, $outermostSortPath, $tag);
        }
    }

    /**
     * Maps the tag set ids of all descendants of $sortPath with the given function, with one statement.
     *
     * @param \Closure(int): int $mapTagSetId
     */
    private function remapTagSetsInRange(ContentStreamLayers $contentStreamLayers, DimensionSpacePoint $dimensionSpacePoint, NodeSortPath $sortPath, \Closure $mapTagSetId): void
    {
        $tagSetIdMap = $this->buildTagSetIdMap(
            $this->distinctTagSetIdsInRange($contentStreamLayers, $dimensionSpacePoint, $sortPath),
            $mapTagSetId
        );
        if ($tagSetIdMap === []) {
            return;
        }

        $hierarchyRelationQuery = $this->hierarchyRelationQueryForRange(
            $contentStreamLayers,
            $dimensionSpacePoint,
            'h.tagsetid IN (' . implode(',', array_map('intval', array_keys($tagSetIdMap))) . ')'
        );
        $tagSetIdSql = self::tagSetIdCaseSql('h.tagsetid', $tagSetIdMap);
        $remapStatement = <<<SQL
            INSERT INTO {$this->tableNames->hierarchyRelation()} (
              id,
              parentnodeanchor,
              childnodeanchor,
              sortpath,
              depth,
              tagsetid,
              dimensionspacepointhash,
              contentstreamlayer
            )
            SELECT
              h.id,
              h.parentnodeanchor,
              h.childnodeanchor,
              h.sortpath,
              h.depth,
              {$tagSetIdSql} AS tagsetid,
              h.dimensionspacepointhash,
              :targetContentStreamLayer AS contentstreamlayer
            FROM
              {$hierarchyRelationQuery->toSql()} h
            ON DUPLICATE KEY UPDATE tagsetid = VALUES(tagsetid)
            SQL;
        try {
            $this->dbal->executeStatement($remapStatement, [
                'targetContentStreamLayer' => $contentStreamLayers->getWriteLayer()->value,
                ...self::rangeParameters($sortPath),
                ...$hierarchyRelationQuery->getParameters()->toDbalValues(),
            ], [
                ...$hierarchyRelationQuery->getParameters()->toDbalTypes(),
            ]);
        } catch (DBALException $e) {
            throw new \RuntimeException(sprintf('Failed to remap tag sets of the descendants of "%s" in content stream %s and dimension space point %s: %s', $sortPath->value, $contentStreamLayers->toDebugString(), $dimensionSpacePoint->toJson(), $e->getMessage()), 1794399302, $e);
        }
    }

    /**
     * @param list<int> $tagSetIds
     * @param \Closure(int): int $mapTagSetId
     * @return array<int,int> old tag set id => new tag set id, only changed ones
     */
    private function buildTagSetIdMap(array $tagSetIds, \Closure $mapTagSetId): array
    {
        $tagSetIdMap = [];
        foreach ($tagSetIds as $tagSetId) {
            $newTagSetId = $mapTagSetId($tagSetId);
            if ($newTagSetId !== $tagSetId) {
                $tagSetIdMap[$tagSetId] = $newTagSetId;
            }
        }
        return $tagSetIdMap;
    }

    /**
     * @return list<int>
     */
    private function distinctTagSetIdsInRange(ContentStreamLayers $contentStreamLayers, DimensionSpacePoint $dimensionSpacePoint, NodeSortPath $sortPath): array
    {
        $hierarchyRelationQuery = $this->hierarchyRelationQueryForRange($contentStreamLayers, $dimensionSpacePoint);
        $distinctTagSetIdsStatement = <<<SQL
            SELECT DISTINCT h.tagsetid FROM {$hierarchyRelationQuery->toSql()} h
            SQL;
        try {
            $tagSetIds = $this->dbal->fetchFirstColumn($distinctTagSetIdsStatement, [
                ...self::rangeParameters($sortPath),
                ...$hierarchyRelationQuery->getParameters()->toDbalValues(),
            ], [
                ...$hierarchyRelationQuery->getParameters()->toDbalTypes(),
            ]);
        } catch (DBALException $e) {
            throw new \RuntimeException(sprintf('Failed to load tag sets of the descendants of "%s" in content stream %s and dimension space point %s: %s', $sortPath->value, $contentStreamLayers->toDebugString(), $dimensionSpacePoint->toJson(), $e->getMessage()), 1794399303, $e);
        }
        return array_values(array_map('intval', $tagSetIds));
    }

    /**
     * Layered hierarchy relations of the descendants range bound to the parameters {@see rangeParameters()}
     */
    private function hierarchyRelationQueryForRange(ContentStreamLayers $contentStreamLayers, DimensionSpacePoint $dimensionSpacePoint, ?string $additionalWhereConditionSql = null): HierarchyRelationSubquery
    {
        $rangeConditionSql = 'h.sortpath >= :tagRangeStart AND h.sortpath < :tagRangeEnd';
        return $this->subqueries->forHierarchyRelation($contentStreamLayers)
            ->withDimensionSpacePoint($dimensionSpacePoint)
            ->withWhereCondition(StaticWhereCondition::fromString(
                'h',
                $additionalWhereConditionSql === null ? $rangeConditionSql : $rangeConditionSql . ' AND ' . $additionalWhereConditionSql
            ))
            // the range also pre-filters the candidates, so the (contentstreamlayer, dimensionspacepointhash, sortpath) index is used
            ->withPossibleWhereCondition(StaticWhereCondition::fromString('h', $rangeConditionSql));
    }

    /**
     * @return array{tagRangeStart: string, tagRangeEnd: string}
     */
    private static function rangeParameters(NodeSortPath $sortPath): array
    {
        return [
            'tagRangeStart' => $sortPath->rangeStart(),
            'tagRangeEnd' => $sortPath->rangeEnd(),
        ];
    }

    /**
     * @param array<int,int> $tagSetIdMap old tag set id => new tag set id
     */
    private static function tagSetIdCaseSql(string $column, array $tagSetIdMap): string
    {
        $sql = 'CASE ' . $column;
        foreach ($tagSetIdMap as $oldTagSetId => $newTagSetId) {
            $sql .= sprintf(' WHEN %d THEN %d', $oldTagSetId, $newTagSetId);
        }
        return $sql . ' ELSE ' . $column . ' END';
    }

    /**
     * @return list<HierarchyRelation>
     */
    private function findTaggedHierarchyRelations(ContentStreamLayers $contentStreamLayers, NodeAggregateId $nodeAggregateId, DimensionSpacePointSet $affectedDimensionSpacePoints): array
    {
        if ($affectedDimensionSpacePoints->isEmpty()) {
            return [];
        }
        return array_values($this->projectionContentGraph->findIngoingHierarchyRelationsForNodeAggregate(
            $contentStreamLayers,
            $nodeAggregateId,
            $affectedDimensionSpacePoints
        ));
    }

    private function tagSetIdForHierarchyRelation(ContentStreamLayers $contentStreamLayers, NodeRelationAnchorPoint $parentNodeAnchorPoint, DimensionSpacePoint $dimensionSpacePoint): int
    {
        if ($parentNodeAnchorPoint->equals(NodeRelationAnchorPoint::forRootEdge())) {
            return TagSets::EMPTY;
        }

        $hierarchyRelationQuery = $this->subqueries->forHierarchyRelation($contentStreamLayers)->withDimensionSpacePoint($dimensionSpacePoint)->withChildNodeRelationAnchor($parentNodeAnchorPoint);
        $tagSetIdStatement = <<<SQL
            SELECT h.tagsetid FROM {$hierarchyRelationQuery->toSql()} h
            SQL;

        try {
            $tagSetId = $this->dbal->fetchOne($tagSetIdStatement, [
                ...$hierarchyRelationQuery->getParameters()->toDbalValues(),
            ], [
                ...$hierarchyRelationQuery->getParameters()->toDbalTypes(),
            ]);
        } catch (DBALException $e) {
            throw new \RuntimeException(sprintf('Failed to fetch tag set for hierarchy parent anchor point "%s" in content subgraph "%s@%s": %s', $parentNodeAnchorPoint->value, $dimensionSpacePoint->toJson(), $contentStreamLayers->toDebugString(), $e->getMessage()), 1716478760, $e);
        }
        if ($tagSetId === false || $tagSetId === null) {
            throw new \RuntimeException(sprintf('Failed to fetch tag set for hierarchy parent anchor point "%s" in content subgraph "%s@%s"', $parentNodeAnchorPoint->value, $dimensionSpacePoint->toJson(), $contentStreamLayers->toDebugString()), 1704199847);
        }
        return (int)$tagSetId;
    }
}
