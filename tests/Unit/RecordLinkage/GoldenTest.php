<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\RecordLinkage\Definition\Golden;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileValidator;
use Fuzzphony\RecordLinkage\Golden\GoldenField;
use Fuzzphony\RecordLinkage\Golden\GoldenRecord;
use Fuzzphony\RecordLinkage\Golden\Survivorship;
use PHPUnit\Framework\TestCase;

/** The pure parts of the golden record: the survivorship rules, the profile option and its validation against the index. */
final class GoldenTest extends TestCase
{
    private const array BASE = ['index' => 'i', 'locales' => ['en'], 'compare' => ['name' => 'person_name'], 'block' => ['name']];

    /** @return array{key: int|string, value: ?string, kind: ?string, recency: ?float, at: ?string} */
    private static function m(int|string $key, ?string $value, ?string $kind = null, ?float $recency = null, ?string $at = null): array
    {
        return ['key' => $key, 'value' => $value, 'kind' => $kind, 'recency' => $recency, 'at' => $at];
    }

    public function testTheDefaultChainTakesTheMostFrequentThenTheMostCompleteThenTheNewest(): void
    {
        $chain = Golden::DEFAULT_CHAIN;
        $mode = Survivorship::decide([self::m(1, 'Kovacs'), self::m(2, 'kovács'), self::m(3, 'Kovacs')], $chain, [], null);
        self::assertSame([1, 'most_frequent'], [$mode->sourceKey, $mode->rule], 'the mode of the normalised value, the lowest key of the tied members');
        self::assertSame(3, $mode->candidates);

        $complete = Survivorship::decide([self::m(1, 'Kovács J.'), self::m(2, 'Kovács János Károly')], $chain, [], null);
        self::assertSame([2, 'most_complete'], [$complete->sourceKey, $complete->rule], 'the mode ties, the most tokens win');

        $recent = Survivorship::decide([self::m(1, 'Anna', null, 100.0, 'old'), self::m(2, 'Bori', null, 200.0, 'new')], $chain, [], null);
        self::assertSame([2, 'most_recent', 'new'], [$recent->sourceKey, $recent->rule, $recent->at]);
    }

    public function testAnEmptyValueNeverWinsUnlessAllAreEmpty(): void
    {
        $one = Survivorship::decide([self::m(1, null), self::m(2, '  '), self::m(3, 'x')], Golden::DEFAULT_CHAIN, [], null);
        self::assertSame([3, 'single', 1], [$one->sourceKey, $one->rule, $one->candidates]);

        $none = Survivorship::decide([self::m(5, null), self::m(4, '')], [Golden::MOST_FREQUENT], [], null);
        self::assertSame([4, 'agreed'], [$none->sourceKey, $none->rule], 'all empty: they agree, the lowest key, still deterministic');
    }

    public function testAnOverrideWinsEvenOverAnEmptyValueButOnlyWhenTheChainHasManual(): void
    {
        $members = [self::m(1, 'a'), self::m(2, null), self::m(3, 'a')];
        $manual = Survivorship::decide($members, Golden::DEFAULT_CHAIN, [], '2');
        self::assertSame([2, 'manual', null], [$manual->sourceKey, $manual->rule, $manual->value]);

        $off = Survivorship::decide($members, [Golden::MOST_FREQUENT], [], '2');
        self::assertSame(['agreed', 1], [$off->rule, $off->sourceKey], 'a chain without manual ignores the override');
        self::assertSame(1, Survivorship::decide($members, Golden::DEFAULT_CHAIN, [], '99')->sourceKey, 'an override of a member that left is ignored');
    }

    public function testSourcePriorityLongestAndTheKeyTieBreak(): void
    {
        $by = Survivorship::decide([self::m('b:1', 'x', 'b'), self::m('a:1', 'y', 'a'), self::m('z:1', 'z', 'zz')], [Golden::SOURCE_PRIORITY], ['a', 'b'], null);
        self::assertSame(['a:1', 'source_priority'], [$by->sourceKey, $by->rule]);

        $unlisted = Survivorship::decide([self::m(1, 'x', 'q'), self::m(2, 'y', 'b')], [Golden::SOURCE_PRIORITY], ['a', 'b'], null);
        self::assertSame(2, $unlisted->sourceKey, 'a source that is not listed ranks last');

        $longest = Survivorship::decide([self::m(1, 'ab'), self::m(2, 'abcd'), self::m(3, 'abc')], [Golden::LONGEST], [], null);
        self::assertSame([2, 'longest'], [$longest->sourceKey, $longest->rule]);

        $tie = Survivorship::decide([self::m(10, 'ab'), self::m(9, 'cd')], [Golden::LONGEST], [], null);
        self::assertSame([9, 'key'], [$tie->sourceKey, $tie->rule], 'natural order of the keys: 9 before 10');
    }

    public function testMostRecentPrefersADatedMemberAndNeedsNoDateToRun(): void
    {
        $dated = Survivorship::decide([self::m(1, 'a', null, null), self::m(2, 'b', null, 5.0, 't')], [Golden::MOST_RECENT], [], null);
        self::assertSame(2, $dated->sourceKey);
        $none = Survivorship::decide([self::m(1, 'a'), self::m(2, 'b')], [Golden::MOST_RECENT], [], null);
        self::assertSame([1, 'key', null], [$none->sourceKey, $none->rule, $none->at]);
    }

    public function testTheRecordsSerialiseWithoutAnotherFieldsValue(): void
    {
        $record = new GoldenRecord(7, 3, ['name' => new GoldenField('A', 1, 'single', 1)], 2);
        self::assertSame(['cluster_id' => 7, 'size' => 3, 'fields' => ['name' => ['value' => 'A', 'source_key' => 1, 'rule' => 'single', 'candidates' => 1, 'at' => null]], 'hidden_fields' => 2], json_decode((string) json_encode($record), true));
    }

    public function testAProfileReadsTheOption(): void
    {
        self::assertNull(ProfileLoader::fromArray('p', self::BASE + ['dedupe' => true])->dedupe?->golden);
        self::assertNull(ProfileLoader::fromArray('p', self::BASE + ['dedupe' => ['golden' => false]])->dedupe?->golden);
        self::assertSame(Golden::DEFAULT_CHAIN, ProfileLoader::fromArray('p', self::BASE + ['dedupe' => ['golden' => true]])->dedupe?->golden?->chain('name'));
        $golden = ProfileLoader::fromArray('p', self::BASE + ['dedupe' => ['golden' => ['fields' => ['name' => ['manual', 'longest']]]]])->dedupe?->golden;
        self::assertNotNull($golden);
        self::assertSame(['manual', 'longest'], $golden->chain('name'));
        self::assertSame(Golden::DEFAULT_CHAIN, $golden->chain('other'));
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function badOptions(): iterable
    {
        yield 'scalar' => ['yes', 'golden must be true, false or a map'];
        yield 'unknown key' => [['rules' => []], 'unknown key "rules"'];
        yield 'unknown rule' => [['fields' => ['name' => ['most_frequnt']]], 'unknown rule "most_frequnt" (did you mean "most_frequent"?)'];
        yield 'empty' => [['fields' => ['name' => []]], 'the rule list must not be empty'];
        yield 'twice' => [['fields' => ['name' => ['manual', 'manual']]], 'a rule is listed twice'];
        yield 'not a list' => [['fields' => ['name' => 'manual']], 'must be a list of rule names'];
        yield 'filters not a map' => [['recent_filters' => 'x'], 'recent_filters must be a map'];
        yield 'filter shape' => [['recent_filters' => ['name' => ['field' => 'status']]], 'must be {field: <index field>, in: [<values>]}'];
        yield 'filter extra key' => [['recent_filters' => ['name' => ['field' => 's', 'in' => ['a'], 'eq' => 1]]], 'must be {field: <index field>, in: [<values>]}'];
        yield 'filter empty in' => [['recent_filters' => ['name' => ['field' => 's', 'in' => []]]], 'needs a field and a non-empty "in" list'];
        yield 'filter without most_recent' => [['fields' => ['name' => ['manual']], 'recent_filters' => ['name' => ['field' => 's', 'in' => ['a']]]], 'has no most_recent to filter'];
        yield 'fields not a map' => [['fields' => 'name'], 'fields must be a map'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badOptions')]
    public function testABadOptionNamesTheProblem(mixed $option, string $expected): void
    {
        try {
            ProfileLoader::fromArray('p', self::BASE + ['dedupe' => ['golden' => $option]]);
            self::fail('expected InvalidDefinition');
        } catch (InvalidDefinition $e) {
            self::assertStringContainsString($expected, $e->getMessage());
        }
    }

    public function testTheValidatorChecksTheRulesAgainstTheIndex(): void
    {
        $plain = IndexDefinition::builder('i')->fromTable('p')->field('name', 'A', fuzzy: true)->build();
        $dated = IndexDefinition::builder('i')->fromTable('p')->field('name', 'A', fuzzy: true)->field('note', 'B', granted: 'ROLE_X')->recencyBy('updated_at')->build();
        $profile = static fn(array $golden) => ProfileLoader::fromArray('p', self::BASE + ['dedupe' => ['golden' => $golden]]);

        self::assertSame([], ProfileValidator::problems($profile(['fields' => ['name' => ['manual', 'longest']]]), $plain));
        self::assertContains('dedupe.golden.fields.name: most_recent needs a recency column on index "i"', ProfileValidator::problems($profile(['fields' => ['name' => ['most_recent']]]), $plain));
        self::assertContains('dedupe.golden.fields.name: source_priority needs a multi-source index (it orders the sources)', ProfileValidator::problems($profile(['fields' => ['name' => ['source_priority']]]), $plain));
        self::assertSame([], ProfileValidator::problems($profile(['fields' => ['name' => ['most_recent']]]), $dated));
        $unknown = implode("\n", ProfileValidator::problems($profile(['fields' => ['nmae' => ['manual']]]), $plain));
        self::assertStringContainsString('"nmae" is not a field of index "i" (did you mean "name"?)', $unknown);
    }

    public function testTheRecencyColumnMayNotBeAGrantedField(): void
    {
        $index = IndexDefinition::builder('i')->fromTable('p')->field('name', 'A', fuzzy: true)->field('seen', 'B', column: 'updated_at', granted: 'ROLE_X')->recencyBy('updated_at')->build();
        $problems = ProfileValidator::problems(ProfileLoader::fromArray('p', self::BASE + ['dedupe' => ['golden' => true]]), $index);

        self::assertContains('dedupe.golden: the recency column "updated_at" of index "i" is also a granted field: the golden record would reveal it', $problems);
    }

    public function testTheMostRecentFilterPicksTheNewestMatchingValueOnly(): void
    {
        $m = static fn(int $k, string $v, float $r, string $status): array => ['key' => $k, 'value' => $v, 'kind' => null, 'recency' => $r, 'at' => 't' . $k, 'gate' => $status];
        $members = [$m(1, 'old', 100.0, 'active'), $m(2, 'mid', 200.0, 'ACTIVE '), $m(3, 'new', 300.0, 'closed')];
        $picked = Survivorship::decide($members, [Golden::MOST_RECENT], [], null, ['active']);
        self::assertSame(['mid', 'most_recent', 't2'], [$picked->value, $picked->rule, $picked->at]);
        // nobody matches: the rule does not narrow, the key breaks the tie
        $none = Survivorship::decide($members, [Golden::MOST_RECENT], [], null, ['open']);
        self::assertSame([1, 'key'], [$none->sourceKey, $none->rule]);
        // no filter: the newest wins
        self::assertSame('new', Survivorship::decide($members, [Golden::MOST_RECENT], [], null)->value);
        // an empty value of the matching member never wins
        $empty = Survivorship::decide([$m(1, 'kept', 100.0, 'active'), $m(2, '', 200.0, 'active')], [Golden::MOST_RECENT], [], null, ['active']);
        self::assertSame('kept', $empty->value);
    }

    public function testTheFilterOptionIsReadAndValidatedAgainstTheIndex(): void
    {
        $index = IndexDefinition::builder('i')->fromTable('p')->field('name', 'A', fuzzy: true)->field('status', 'B')->recencyBy('updated_at')->build();
        $profile = static fn(array $filters) => ProfileLoader::fromArray('p', self::BASE + ['dedupe' => ['golden' => ['recent_filters' => $filters]]]);
        $golden = $profile(['name' => ['field' => 'status', 'in' => ['active']]])->dedupe?->golden;
        self::assertNotNull($golden);
        self::assertSame(['field' => 'status', 'in' => ['active']], $golden->recentFilter('name'));
        self::assertNull($golden->recentFilter('status'));
        self::assertSame([], ProfileValidator::problems($profile(['name' => ['field' => 'status', 'in' => ['active']]]), $index));
        $bad = implode("\n", ProfileValidator::problems($profile(['name' => ['field' => 'statuz', 'in' => ['a']], 'nope' => ['field' => 'status', 'in' => ['a']]]), $index));
        self::assertStringContainsString('the filter field "statuz" is not a field of index "i" (did you mean "status"?)', $bad);
        self::assertStringContainsString('recent_filters.nope: "nope" is not a field', $bad);
        $plain = IndexDefinition::builder('i')->fromTable('p')->field('name', 'A', fuzzy: true)->field('status', 'B')->build();
        self::assertContains('dedupe.golden.recent_filters.name: most_recent needs a recency column on index "i"', ProfileValidator::problems($profile(['name' => ['field' => 'status', 'in' => ['a']]]), $plain));
    }
    public function testAGoldenFieldSerialisesItsProvenanceOnly(): void
    {
        $field = new \Fuzzphony\RecordLinkage\Golden\GoldenField("Anna", 7, "most_recent", 3, "2026-01-02");

        self::assertSame(["value" => "Anna", "source_key" => 7, "rule" => "most_recent", "candidates" => 3, "at" => "2026-01-02"], $field->jsonSerialize());
        self::assertSame("{\"value\":\"Anna\",\"source_key\":7,\"rule\":\"most_recent\",\"candidates\":3,\"at\":\"2026-01-02\"}", json_encode($field));
    }
}
