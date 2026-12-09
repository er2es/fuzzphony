<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\Dedupe;
use Fuzzphony\RecordLinkage\Definition\LinkProfile;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Doctor\DecisionDoctor;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Review\AuditChain;
use Fuzzphony\RecordLinkage\Review\ClusterInfo;
use Fuzzphony\RecordLinkage\Review\DecisionOutcome;
use Fuzzphony\RecordLinkage\Review\DecisionStore;
use Fuzzphony\RecordLinkage\Review\ReviewDecision;
use Fuzzphony\RecordLinkage\Review\ReviewPage;
use Fuzzphony\RecordLinkage\Review\ReviewPair;
use Fuzzphony\RecordLinkage\Scoring\FieldComparison;
use Fuzzphony\RecordLinkage\Scoring\Model;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReviewTest extends TestCase
{
    private static function index(string $id = 'int', bool $composite = false): IndexDefinition
    {
        return $composite
            ? IndexDefinition::builder('people')->fromTable('people', ['org', 'num'])->idType(['org' => 'string', 'num' => 'int'])->field('name', 'A')->build()
            : IndexDefinition::builder('people')->fromTable('people')->idType($id)->field('name', 'A')->build();
    }

    /** @return iterable<string, array{string, bool, mixed, ?string}> */
    public static function keys(): iterable
    {
        yield 'int' => ['int', false, 42, '42'];
        yield 'int digits' => ['int', false, '-7', '-7'];
        yield 'int leading zero' => ['int', false, '007', null];
        yield 'int overflow' => ['int', false, '99999999999999999999', null];
        yield 'int injection' => ['int', false, '1 OR 1=1', null];
        yield 'int float' => ['int', false, 1.5, null];
        yield 'uuid' => ['uuid', false, 'A0EEBC99-9C0B-4EF8-BB6D-6BB9BD380A11', 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11'];
        yield 'uuid bad' => ['uuid', false, 'a0eebc99', null];
        yield 'uuid newline' => ['uuid', false, "a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11
", null];
        yield 'int newline' => ['int', false, "42
", null];
        yield 'string' => ['string', false, "O'Brien; --", "O'Brien; --"];
        yield 'string int' => ['string', false, 12, '12'];
        yield 'string empty' => ['string', false, '', null];
        yield 'string nul' => ['string', false, "a\0b", null];
        yield 'string bad utf8' => ['string', false, "\xff", null];
        yield 'string long' => ['string', false, str_repeat('x', 1025), null];
        yield 'composite array' => ['int', true, ['org' => 'hu', 'num' => 5], 'hu|5'];
        yield 'composite string' => ['int', true, 'hu|5', 'hu|5'];
        yield 'composite int' => ['int', true, 5, null];
        yield 'composite missing part' => ['int', true, ['org' => 'hu'], null];
    }

    #[DataProvider('keys')]
    public function testAKeyIsCanonicalOrRefusedWithoutItsValue(string $type, bool $composite, mixed $key, ?string $expected): void
    {
        $index = self::index($type, $composite);
        if ($expected !== null) {
            self::assertSame($expected, DecisionStore::key($index, $key));

            return;
        }
        try {
            DecisionStore::key($index, $key);
            self::fail('refused');
        } catch (InvalidQuery $e) {
            self::assertStringContainsString('A key of index "people"', $e->getMessage());
            if (is_string($key) && strlen($key) > 3) {
                self::assertStringNotContainsString($key, $e->getMessage());
            }
        }
    }

    public function testAnExplanationShowsOnlyTheVisibleFieldsAndNothingWhenTheModelDiffers(): void
    {
        $profile = ProfileLoader::fromArray('p', ['index' => 'people', 'locales' => ['hu'], 'compare' => ['name' => 'person_name', 'born' => 'date', 'tax' => 'exact'], 'block' => ['name']]);
        $comparators = ComparatorFactory::build($profile, PackLoader::load(['hu']));
        $model = Model::fromPriors($comparators);
        $levels = [0, 0, 0];
        $all = DecisionStore::explain($comparators, $model, $levels, ['name', 'born', 'tax']);
        self::assertSame(['name', 'born', 'tax'], array_map(static fn(FieldComparison $f): string => $f->name, $all));
        self::assertSame($comparators['born']->levels()[0], $all[1]->level);
        // a hidden comparator's level is never shown (its agreement would leak), the others keep their own levels
        $visible = DecisionStore::explain($comparators, $model, $levels, ['name', 'tax']);
        self::assertSame(['name', 'tax'], array_map(static fn(FieldComparison $f): string => $f->name, $visible));
        self::assertEquals([$all[0], $all[2]], $visible);
        // a level index the comparator does not have, too few levels, or a model without the level: no explanation rather than a wrong one
        self::assertSame([], DecisionStore::explain($comparators, $model, [0, 99, 0], ['name', 'born', 'tax']));
        self::assertSame([], DecisionStore::explain($comparators, $model, [0], ['name', 'born', 'tax']));
        self::assertSame([], DecisionStore::explain($comparators, new Model(0.1, ['name' => ['other' => [0.5, 0.5]]]), [0, 0, 0], ['name']));
        $missing = array_search('missing', $comparators['tax']->levels(), true);
        self::assertIsInt($missing);
        self::assertSame(0.0, DecisionStore::explain($comparators, $model, [0, 0, $missing], ['tax'])[0]->weight, 'a missing field weighs nothing');
    }

    public function testTheAuditHashCoversEveryFieldAndTheChain(): void
    {
        $at = '2026-11-29T10:00:00.000001Z';
        $d = str_repeat("\x01", 32);
        $hash = AuditChain::rowHash('prev', 'string:a', 7, $at, 'decide', 's', null, 'user:jane', 'api', true, $d);
        self::assertSame(32, strlen($hash));
        $variants = [
            AuditChain::rowHash(null, 'string:a', 7, $at, 'decide', 's', null, 'user:jane', 'api', true, $d),
            AuditChain::rowHash('prev', '', 7, $at, 'decide', 's', null, 'user:jane', 'api', true, $d),
            AuditChain::rowHash('prev', 'string:a', 8, $at, 'decide', 's', null, 'user:jane', 'api', true, $d),
            AuditChain::rowHash('prev', 'string:a', 7, '2026-11-29T10:00:00.000002Z', 'decide', 's', null, 'user:jane', 'api', true, $d),
            AuditChain::rowHash('prev', 'string:a', 7, $at, 'undo', 's', null, 'user:jane', 'api', true, $d),
            AuditChain::rowHash('prev', 'string:a', 7, $at, 'decide', 'd', null, 'user:jane', 'api', true, $d),
            AuditChain::rowHash('prev', 'string:a', 7, $at, 'decide', 's', 's', 'user:jane', 'api', true, $d),
            AuditChain::rowHash('prev', 'string:a', 7, $at, 'decide', 's', null, 'user:mallory', 'api', true, $d),
            AuditChain::rowHash('prev', 'string:a', 7, $at, 'decide', 's', null, 'user:jane', 'command', true, $d),
            AuditChain::rowHash('prev', 'string:a', 7, $at, 'decide', 's', null, 'user:jane', 'api', false, $d),
            AuditChain::rowHash('prev', 'string:a', 7, $at, 'decide', 's', null, 'user:jane', 'api', true, str_repeat("\x02", 32)),
        ];
        foreach ($variants as $i => $variant) {
            self::assertNotSame($hash, $variant, 'field ' . $i);
        }
        self::assertSame(hash('sha256', "n\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00string:a\x1f1\x1f2", true), AuditChain::subjectDigest("n\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00", 'string:a', '1', '2'));
    }

    public function testTheValueObjectsSerialiseKeysAndLevelsOnly(): void
    {
        self::assertSame(ReviewDecision::Same, ReviewDecision::fromLabel('same'));
        self::assertSame(ReviewDecision::Different, ReviewDecision::fromLabel('different'));
        self::assertNull(ReviewDecision::fromLabel('maybe'));
        self::assertSame('different', ReviewDecision::Different->label());
        $field = new FieldComparison('name', 'exact', 3.5, 0.9, 0.08);
        $pair = new ReviewPair(1, 2, 0.5, [$field], 4, 3, true, ReviewDecision::Same);
        self::assertSame(['a' => 1, 'b' => 2, 'probability' => 0.5, 'fields' => [$field->toArray()], 'run_id' => 4, 'weights_version' => 3, 'guard_cut' => true, 'previous' => 'same'], $pair->jsonSerialize());
        self::assertSame(['pairs' => [$pair->toArray()], 'next' => 'x'], (new ReviewPage([$pair], 'x'))->jsonSerialize());
        $cluster = new ClusterInfo(9, [1, 2, 3], 4);
        self::assertSame(3, $cluster->size());
        self::assertSame(['cluster_id' => 9, 'size' => 3, 'members' => [1, 2, 3], 'run_id' => 4, 'guard_cut' => false], $cluster->jsonSerialize());
        $outcome = new DecisionOutcome(1, 2, null, ReviewDecision::Different, true, 5, [[1, 3]], 'why');
        self::assertSame(['a' => 1, 'b' => 2, 'decision' => null, 'previous' => 'different', 'changed' => true, 'decision_id' => 5, 'conflicts' => [[1, 3]], 'explanation' => 'why'], $outcome->jsonSerialize());
    }

    public function testTheDecisionOptionsAndTheStoredTenantKey(): void
    {
        $d = new Dedupe();
        self::assertTrue($d->notes);
        self::assertTrue($d->auditChain);
        $p = ProfileLoader::fromArray('m', ['index' => 'i', 'locales' => ['hu'], 'compare' => ['a' => 'exact'], 'block' => ['a'], 'dedupe' => ['notes' => false, 'audit_chain' => false]]);
        self::assertNotNull($p->dedupe);
        self::assertFalse($p->dedupe->notes);
        self::assertFalse($p->dedupe->auditChain);
        try {
            ProfileLoader::fromArray('m', ['index' => 'i', 'locales' => ['hu'], 'compare' => ['a' => 'exact'], 'block' => ['a'], 'dedupe' => ['notes' => 'no']]);
            self::fail('refused');
        } catch (InvalidDefinition $e) {
            self::assertStringContainsString('notes and audit_chain booleans', implode(' ', $e->violations));
        }
        $built = (new LinkProfile('m', 'i'))->compare('a', \Fuzzphony\RecordLinkage\Definition\Comparator::exact())->block('a')->locales('hu')->dedupe(notes: false, auditChain: false)->build();
        self::assertFalse($built->dedupe?->notes);
        self::assertNull(DecisionDoctor::tenant(''));
        self::assertSame(7, DecisionDoctor::tenant('int:7'));
        self::assertSame('hu:x', DecisionDoctor::tenant('string:hu:x'));
    }
}
