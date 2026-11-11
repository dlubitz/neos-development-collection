<?php

declare(strict_types=1);

namespace Neos\ContentGraph\DoctrineDbalAdapter\Tests\Unit\Domain\Projection;

use Doctrine\DBAL\Connection;
use Neos\ContentGraph\DoctrineDbalAdapter\ContentGraphTableNames;
use Neos\ContentGraph\DoctrineDbalAdapter\Domain\Projection\TagSets;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Dto\SubtreeTag;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Dto\SubtreeTags;
use Neos\ContentRepository\Core\Projection\ContentGraph\NodeTags;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The database is replaced by an in-memory fake of the tag set table, which mimics
 * `INSERT ... ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)` on the unique hash.
 *
 * @internal
 */
class TagSetsTest extends TestCase
{
    /**
     * @var array<int, array{tags: string, hash: string}>
     */
    private array $rows = [];

    private int $lastInsertId = 0;

    private TagSets $tagSets;

    protected function setUp(): void
    {
        $this->rows = [];
        $this->lastInsertId = 0;

        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(function (string $sql, array $parameters): int {
            foreach ($this->rows as $id => $row) {
                if ($row['hash'] === $parameters['hash']) {
                    $this->lastInsertId = $id;
                    return 2;
                }
            }
            $this->lastInsertId = count($this->rows) + 1;
            $this->rows[$this->lastInsertId] = ['tags' => $parameters['tags'], 'hash' => $parameters['hash']];
            return 1;
        });
        $connection->method('lastInsertId')->willReturnCallback(fn () => (string)$this->lastInsertId);
        $connection->method('fetchOne')->willReturnCallback(fn (string $sql, array $parameters) => $this->rows[$parameters['id']]['tags'] ?? false);

        $this->tagSets = new TagSets($connection, ContentGraphTableNames::create(ContentRepositoryId::fromString('default')));
    }

    #[Test]
    public function emptySetIsZeroAndHasNoRow(): void
    {
        self::assertSame(TagSets::EMPTY, $this->tagSets->intern(NodeTags::createEmpty()));
        self::assertSame([], $this->rows);
        self::assertTrue($this->tagSets->get(TagSets::EMPTY)->isEmpty());
    }

    #[Test]
    public function encodeIsCanonical(): void
    {
        self::assertSame('{"a":null,"b":true}', TagSets::encode(['b' => true, 'a' => false]));
        self::assertSame(TagSets::encode(['b' => true, 'a' => false]), TagSets::encode(['a' => false, 'b' => true]));
        self::assertSame(TagSets::hash(['b' => true, 'a' => false]), TagSets::hash(['a' => false, 'b' => true]));
        self::assertNotSame(TagSets::hash(['a' => true]), TagSets::hash(['a' => false]));
        self::assertSame(20, strlen(TagSets::hash(['a' => true])));
        self::assertSame('{}', TagSets::encode([]));
    }

    #[Test]
    public function equalSetsAreInternedOnce(): void
    {
        $first = $this->tagSets->intern(self::nodeTags(['disabled'], ['removed']));
        $second = $this->tagSets->intern(self::nodeTags(['disabled'], ['removed']));
        $other = $this->tagSets->intern(self::nodeTags([], ['disabled', 'removed']));

        self::assertSame($first, $second);
        self::assertNotSame($first, $other);
        self::assertCount(2, $this->rows);
        self::assertTrue($this->tagSets->get($first)->equals(self::nodeTags(['disabled'], ['removed'])));
    }

    #[Test]
    public function withExplicit(): void
    {
        $empty = TagSets::EMPTY;
        $explicit = $this->tagSets->withExplicit($empty, self::tag('a'));
        self::assertTrue($this->tagSets->get($explicit)->equals(self::nodeTags(['a'], [])));
        self::assertSame($explicit, $this->tagSets->withExplicit($explicit, self::tag('a')));

        $inherited = $this->tagSets->intern(self::nodeTags([], ['a']));
        self::assertSame($explicit, $this->tagSets->withExplicit($inherited, self::tag('a')));
    }

    #[Test]
    public function withInheritedNeverOverwritesExistingTags(): void
    {
        $inherited = $this->tagSets->withInherited(TagSets::EMPTY, self::tag('a'));
        self::assertTrue($this->tagSets->get($inherited)->equals(self::nodeTags([], ['a'])));
        self::assertSame($inherited, $this->tagSets->withInherited($inherited, self::tag('a')));

        $explicit = $this->tagSets->intern(self::nodeTags(['a'], []));
        self::assertSame($explicit, $this->tagSets->withInherited($explicit, self::tag('a')));
    }

    #[Test]
    public function withoutInheritedKeepsExplicitTags(): void
    {
        $inherited = $this->tagSets->intern(self::nodeTags(['b'], ['a']));
        $withoutA = $this->tagSets->withoutInherited($inherited, self::tag('a'));
        self::assertTrue($this->tagSets->get($withoutA)->equals(self::nodeTags(['b'], [])));

        $explicit = $this->tagSets->intern(self::nodeTags(['a'], []));
        self::assertSame($explicit, $this->tagSets->withoutInherited($explicit, self::tag('a')));

        $onlyInherited = $this->tagSets->intern(self::nodeTags([], ['a']));
        self::assertSame(TagSets::EMPTY, $this->tagSets->withoutInherited($onlyInherited, self::tag('a')));
    }

    #[Test]
    public function withoutExplicitKeepsInheritedTags(): void
    {
        $explicit = $this->tagSets->intern(self::nodeTags(['a'], ['b']));
        $withoutA = $this->tagSets->withoutExplicit($explicit, self::tag('a'));
        self::assertTrue($this->tagSets->get($withoutA)->equals(self::nodeTags([], ['b'])));

        $inherited = $this->tagSets->intern(self::nodeTags([], ['a']));
        self::assertSame($inherited, $this->tagSets->withoutExplicit($inherited, self::tag('a')));
    }

    #[Test]
    public function withExplicitAsInherited(): void
    {
        $explicit = $this->tagSets->intern(self::nodeTags(['a', 'b'], []));
        $result = $this->tagSets->withExplicitAsInherited($explicit, self::tag('a'));
        self::assertTrue($this->tagSets->get($result)->equals(self::nodeTags(['b'], ['a'])));
        self::assertSame(TagSets::EMPTY, $this->tagSets->withExplicitAsInherited(TagSets::EMPTY, self::tag('a')));
    }

    #[Test]
    public function asInherited(): void
    {
        self::assertSame(TagSets::EMPTY, $this->tagSets->asInherited(TagSets::EMPTY));

        $mixed = $this->tagSets->intern(self::nodeTags(['a'], ['b']));
        $result = $this->tagSets->asInherited($mixed);
        self::assertTrue($this->tagSets->get($result)->equals(self::nodeTags([], ['a', 'b'])));

        // already all inherited: no new set
        $rowCount = count($this->rows);
        self::assertSame($result, $this->tagSets->asInherited($result));
        self::assertCount($rowCount, $this->rows);
    }

    #[Test]
    public function containsAndTagLists(): void
    {
        $tagSetId = $this->tagSets->intern(self::nodeTags(['a'], ['b']));

        self::assertTrue($this->tagSets->contains($tagSetId, self::tag('a')));
        self::assertTrue($this->tagSets->contains($tagSetId, self::tag('b')));
        self::assertFalse($this->tagSets->contains($tagSetId, self::tag('c')));
        self::assertTrue($this->tagSets->containsExplicit($tagSetId, self::tag('a')));
        self::assertFalse($this->tagSets->containsExplicit($tagSetId, self::tag('b')));
        self::assertTrue($this->tagSets->containsInherited($tagSetId, self::tag('b')));
        self::assertFalse($this->tagSets->containsInherited($tagSetId, self::tag('a')));

        self::assertSame(['a', 'b'], array_map(static fn (SubtreeTag $tag) => $tag->value, $this->tagSets->allTags($tagSetId)));
        self::assertSame(['b'], array_map(static fn (SubtreeTag $tag) => $tag->value, $this->tagSets->inheritedTags($tagSetId)));
        self::assertSame([], $this->tagSets->allTags(TagSets::EMPTY));
    }

    #[Test]
    public function tagsAreLoadedAfterReset(): void
    {
        $tagSetId = $this->tagSets->intern(self::nodeTags(['a'], ['b']));
        $this->tagSets->reset();
        self::assertTrue($this->tagSets->get($tagSetId)->equals(self::nodeTags(['a'], ['b'])));
    }

    #[Test]
    public function unknownTagSetIdFails(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->tagSets->get(4711);
    }

    #[Test]
    public function jsonPath(): void
    {
        self::assertSame('$."disabled"', TagSets::jsonPath(self::tag('disabled')));
    }

    /**
     * @param list<string> $explicit
     * @param list<string> $inherited
     */
    private static function nodeTags(array $explicit, array $inherited): NodeTags
    {
        return NodeTags::create(SubtreeTags::fromStrings(...$explicit), SubtreeTags::fromStrings(...$inherited));
    }

    private static function tag(string $value): SubtreeTag
    {
        return SubtreeTag::fromString($value);
    }
}
