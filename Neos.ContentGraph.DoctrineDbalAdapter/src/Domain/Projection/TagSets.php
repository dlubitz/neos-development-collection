<?php

/*
 * This file is part of the Neos.ContentGraph.DoctrineDbalAdapter package.
 *
 * (c) Contributors of the Neos Project - www.neos.io
 *
 * This package is Open Source Software. For the full copyright and license
 * information, please view the LICENSE file which was distributed with this
 * source code.
 */

declare(strict_types=1);

namespace Neos\ContentGraph\DoctrineDbalAdapter\Domain\Projection;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;
use Neos\ContentGraph\DoctrineDbalAdapter\ContentGraphTableNames;
use Neos\ContentGraph\DoctrineDbalAdapter\Domain\Repository\NodeFactory;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Dto\SubtreeTag;
use Neos\ContentRepository\Core\Projection\ContentGraph\NodeTags;

/**
 * Write side access to the interned subtree tag sets {@see ContentGraphTableNames::tagSet()}
 *
 * Each hierarchy relation references exactly one tag set via its `tagsetid` column. A tag set is the full set of
 * subtree tags of that relation, explicit (`true`) and inherited (`null`), in the JSON shape of
 * {@see NodeTags::jsonSerialize()}.
 *
 * Tag sets are immutable and append-only. Equal sets are stored only once (interned by hash), so they are shared by
 * any number of hierarchy relations across all content stream layers without any layering of their own.
 * Changing the tags of a relation means pointing it to another tag set id.
 *
 * The empty set is {@see self::EMPTY} and has no row.
 *
 * Internally a tag set is handled as canonical array `array<string, bool>`: tag => true (explicit) or false (inherited),
 * sorted by tag.
 *
 * Caching: only `id => tags` is kept in memory, as an id never changes its content. Interning always asks the
 * database, because a cached `hash => id` could point to a row that was rolled back (e.g. {@see \Neos\ContentRepository\Core\Projection\ProjectionInterface::inSimulation()}).
 *
 * @internal
 */
final class TagSets
{
    public const int EMPTY = 0;

    /**
     * @var array<int, array<string, bool>>
     */
    private array $tagsById = [];

    public function __construct(
        private readonly Connection $dbal,
        private readonly ContentGraphTableNames $tableNames,
    ) {
    }

    public function intern(NodeTags $tags): int
    {
        return $this->internArray(self::fromNodeTags($tags));
    }

    public function get(int $tagSetId): NodeTags
    {
        if ($tagSetId === self::EMPTY) {
            return NodeTags::createEmpty();
        }
        return NodeFactory::extractNodeTagsFromJson(self::encode($this->getArray($tagSetId)));
    }

    public function contains(int $tagSetId, SubtreeTag $tag): bool
    {
        return array_key_exists($tag->value, $this->getArray($tagSetId));
    }

    public function containsExplicit(int $tagSetId, SubtreeTag $tag): bool
    {
        return ($this->getArray($tagSetId)[$tag->value] ?? false) === true;
    }

    public function containsInherited(int $tagSetId, SubtreeTag $tag): bool
    {
        return ($this->getArray($tagSetId)[$tag->value] ?? true) === false;
    }

    /**
     * All tags of the set, explicit and inherited
     *
     * @return list<SubtreeTag>
     */
    public function allTags(int $tagSetId): array
    {
        return array_map(
            static fn (string $tag) => SubtreeTag::fromString($tag),
            array_map('strval', array_keys($this->getArray($tagSetId)))
        );
    }

    /**
     * Only the inherited tags of the set
     *
     * @return list<SubtreeTag>
     */
    public function inheritedTags(int $tagSetId): array
    {
        return array_map(
            static fn (string $tag) => SubtreeTag::fromString($tag),
            array_map('strval', array_keys(array_filter($this->getArray($tagSetId), static fn (bool $explicit) => !$explicit)))
        );
    }

    /**
     * The tag becomes explicit; an inherited tag is turned into an explicit one
     */
    public function withExplicit(int $tagSetId, SubtreeTag $tag): int
    {
        return $this->derive($tagSetId, static fn (array $tags) => self::applyWithExplicit($tags, $tag));
    }

    /**
     * Adds the tag as inherited, unless the set already contains it (explicit or inherited)
     */
    public function withInherited(int $tagSetId, SubtreeTag $tag): int
    {
        return $this->derive($tagSetId, static fn (array $tags) => self::applyWithInherited($tags, $tag));
    }

    /**
     * Removes the tag only if it is inherited; an explicit tag stays
     */
    public function withoutInherited(int $tagSetId, SubtreeTag $tag): int
    {
        return $this->derive($tagSetId, static fn (array $tags) => self::applyWithoutInherited($tags, $tag));
    }

    /**
     * Turns an explicit tag into an inherited one
     */
    public function withExplicitAsInherited(int $tagSetId, SubtreeTag $tag): int
    {
        return $this->derive($tagSetId, static fn (array $tags) => self::applyWithExplicitAsInherited($tags, $tag));
    }

    /**
     * Removes the tag only if it is explicit; an inherited tag stays
     */
    public function withoutExplicit(int $tagSetId, SubtreeTag $tag): int
    {
        return $this->derive($tagSetId, static fn (array $tags) => self::applyWithoutExplicit($tags, $tag));
    }

    /**
     * All tags as inherited, the tag set for a new child of a relation with this tag set
     */
    public function asInherited(int $tagSetId): int
    {
        return $this->derive($tagSetId, static fn (array $tags) => self::applyAsInherited($tags));
    }

    /**
     * @return list<int>
     */
    public function idsContainingExplicit(SubtreeTag $tag): array
    {
        try {
            $ids = $this->dbal->fetchFirstColumn(
                // LIKE as MariaDB returns the JSON literal as string
                'SELECT id FROM ' . $this->tableNames->tagSet() . ' WHERE JSON_EXTRACT(tags, :tagPath) LIKE \'true\'',
                ['tagPath' => self::jsonPath($tag)]
            );
        } catch (DBALException $e) {
            throw new \RuntimeException(sprintf('Failed to load tag sets containing explicit tag "%s": %s', $tag->value, $e->getMessage()), 1794399101, $e);
        }
        return array_map('intval', $ids);
    }

    public function reset(): void
    {
        $this->tagsById = [];
    }

    /**
     * JSON path of a tag for the JSON functions, e.g. `$."disabled"`
     */
    public static function jsonPath(SubtreeTag $tag): string
    {
        return '$."' . $tag->value . '"';
    }

    /**
     * Canonical JSON of a tag set: keys sorted, `true` for explicit and `null` for inherited tags
     *
     * @param array<string, bool> $tags
     */
    public static function encode(array $tags): string
    {
        $tags = self::canonicalize($tags);
        try {
            return json_encode(
                array_map(static fn (bool $explicit) => $explicit ? true : null, $tags),
                JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT
            );
        } catch (\JsonException $e) {
            throw new \RuntimeException(sprintf('Failed to JSON-encode tag set: %s', $e->getMessage()), 1794399102, $e);
        }
    }

    /**
     * Binary sha1 of the canonical JSON, computed in PHP as MySQL and MariaDB normalize stored JSON differently
     *
     * @param array<string, bool> $tags
     */
    public static function hash(array $tags): string
    {
        return sha1(self::encode($tags), true);
    }

    /**
     * @return array<string, bool>
     */
    public static function fromNodeTags(NodeTags $tags): array
    {
        $result = [];
        foreach ($tags->jsonSerialize() as $tag => $explicit) {
            $result[(string)$tag] = $explicit === true;
        }
        return self::canonicalize($result);
    }

    /**
     * @param array<string, bool> $tags
     * @return array<string, bool>
     */
    public static function applyWithExplicit(array $tags, SubtreeTag $tag): array
    {
        $tags[$tag->value] = true;
        return $tags;
    }

    /**
     * @param array<string, bool> $tags
     * @return array<string, bool>
     */
    public static function applyWithInherited(array $tags, SubtreeTag $tag): array
    {
        if (!array_key_exists($tag->value, $tags)) {
            $tags[$tag->value] = false;
        }
        return $tags;
    }

    /**
     * @param array<string, bool> $tags
     * @return array<string, bool>
     */
    public static function applyWithoutInherited(array $tags, SubtreeTag $tag): array
    {
        if (($tags[$tag->value] ?? true) === false) {
            unset($tags[$tag->value]);
        }
        return $tags;
    }

    /**
     * @param array<string, bool> $tags
     * @return array<string, bool>
     */
    public static function applyWithExplicitAsInherited(array $tags, SubtreeTag $tag): array
    {
        if (($tags[$tag->value] ?? false) === true) {
            $tags[$tag->value] = false;
        }
        return $tags;
    }

    /**
     * @param array<string, bool> $tags
     * @return array<string, bool>
     */
    public static function applyWithoutExplicit(array $tags, SubtreeTag $tag): array
    {
        if (($tags[$tag->value] ?? false) === true) {
            unset($tags[$tag->value]);
        }
        return $tags;
    }

    /**
     * @param array<string, bool> $tags
     * @return array<string, bool>
     */
    public static function applyAsInherited(array $tags): array
    {
        return array_map(static fn () => false, $tags);
    }

    /**
     * @param \Closure(array<string, bool>): array<string, bool> $operation
     */
    private function derive(int $tagSetId, \Closure $operation): int
    {
        $tags = $this->getArray($tagSetId);
        $derivedTags = self::canonicalize($operation($tags));
        if ($derivedTags === $tags) {
            return $tagSetId;
        }
        return $this->internArray($derivedTags);
    }

    /**
     * @param array<string, bool> $tags
     */
    private function internArray(array $tags): int
    {
        $tags = self::canonicalize($tags);
        if ($tags === []) {
            return self::EMPTY;
        }
        try {
            $this->dbal->executeStatement(
                'INSERT INTO ' . $this->tableNames->tagSet() . ' (tags, hash) VALUES (:tags, :hash)'
                . ' ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)',
                [
                    'tags' => self::encode($tags),
                    'hash' => self::hash($tags),
                ]
            );
            $tagSetId = (int)$this->dbal->lastInsertId();
        } catch (DBALException $e) {
            throw new \RuntimeException(sprintf('Failed to intern tag set %s: %s', self::encode($tags), $e->getMessage()), 1794399103, $e);
        }
        if ($tagSetId === self::EMPTY) {
            throw new \RuntimeException(sprintf('Failed to intern tag set %s: no id returned', self::encode($tags)), 1794399104);
        }
        $this->tagsById[$tagSetId] = $tags;
        return $tagSetId;
    }

    /**
     * @return array<string, bool>
     */
    private function getArray(int $tagSetId): array
    {
        if ($tagSetId === self::EMPTY) {
            return [];
        }
        if (!isset($this->tagsById[$tagSetId])) {
            try {
                $tagsJson = $this->dbal->fetchOne(
                    'SELECT tags FROM ' . $this->tableNames->tagSet() . ' WHERE id = :id',
                    ['id' => $tagSetId]
                );
            } catch (DBALException $e) {
                throw new \RuntimeException(sprintf('Failed to load tag set %d: %s', $tagSetId, $e->getMessage()), 1794399105, $e);
            }
            if (!is_string($tagsJson)) {
                throw new \RuntimeException(sprintf('Tag set %d does not exist', $tagSetId), 1794399106);
            }
            $this->tagsById[$tagSetId] = self::fromNodeTags(NodeFactory::extractNodeTagsFromJson($tagsJson));
        }
        return $this->tagsById[$tagSetId];
    }

    /**
     * @param array<string, bool> $tags
     * @return array<string, bool>
     */
    private static function canonicalize(array $tags): array
    {
        ksort($tags, SORT_STRING);
        return $tags;
    }
}
