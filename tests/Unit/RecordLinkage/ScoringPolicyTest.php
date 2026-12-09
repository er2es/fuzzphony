<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\Engine\Postgres\Sql\Sql;
use Fuzzphony\RecordLinkage\Compare\Comparison;
use Fuzzphony\RecordLinkage\Definition\Comparator as C;
use Fuzzphony\RecordLinkage\Definition\LinkProfile;
use Fuzzphony\RecordLinkage\Definition\Rule;
use Fuzzphony\RecordLinkage\Scoring\LevelCodec;
use Fuzzphony\RecordLinkage\Scoring\MatchThresholds;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Scoring\RuleSet;
use Fuzzphony\RecordLinkage\Scoring\Scorer;
use Fuzzphony\RecordLinkage\Scoring\ScoringPolicy;
use Fuzzphony\RecordLinkage\Scoring\Verdict;
use Fuzzphony\RecordLinkage\Scoring\VerdictCode;
use Fuzzphony\RecordLinkage\Store\PgArray;
use PHPUnit\Framework\TestCase;

/** The single scoring pipeline gives exactly what Scorer + RuleSet gave, and the stored level / verdict / array codecs round-trip. */
final class ScoringPolicyTest extends TestCase
{
    public function testPolicyEqualsScorerThenRules(): void
    {
        $profile = (new LinkProfile('p', 'people'))->locales('hu')->compare('name', C::personName())->compare('born', C::date())->block('name')
            ->rule('no_name', new Rule(all: ['name' => ['disagree']], cap: 'non_match'))->build();
        $model = new Model(0.5, [
            'name' => ['exact' => [0.8, 0.01], 'disagree' => [0.1, 0.94]],
            'born' => ['exact' => [0.9, 0.001], 'disagree' => [0.1, 0.999]],
        ]);
        $t = new MatchThresholds(0.9, 0.4);
        $self = ['name' => new Comparison('exact'), 'born' => new Comparison('exact')];
        $c = ['name' => new Comparison('disagree'), 'born' => new Comparison('exact')];
        $scorer = new Scorer($model);
        $expected = RuleSet::of($profile, $t)->apply($scorer->score($c), $c);
        $policy = new ScoringPolicy($profile, $model, $t);
        $selfScore = $policy->probe($self);
        $pair = $policy->pair($selfScore, $c);

        self::assertEquals($scorer->score($self), $selfScore);
        self::assertEquals($expected, $pair->score);
        self::assertSame($scorer->similarity($expected, $selfScore), $pair->similarity());
        self::assertSame($scorer->compared($expected, $selfScore), $pair->compared());
        self::assertSame($t->verdict($expected->probability), $pair->verdict($t));
        self::assertSame(Verdict::NonMatch, $pair->verdict($t));
        self::assertSame('v', VerdictCode::of($pair->verdict($t))->value);
    }

    public function testLevelCodecRoundTrip(): void
    {
        self::assertSame([1, 0, 12], LevelCodec::decode(LevelCodec::literal([1, 0, 12])));
        self::assertSame([], LevelCodec::decode('{}'));
    }

    public function testPgArrayEqualsSqlArrayLiteralForIntsAndStrings(): void
    {
        self::assertSame(Sql::arrayLiteral([1, 2, 3]), PgArray::of([1, 2, 3]));
        self::assertSame(Sql::arrayLiteral(['a"b', 'c\d']), PgArray::of(['a"b', 'c\d']));
        self::assertSame('{NULL,t,"x",0.5}', PgArray::of([null, true, 'x', 0.5]));
    }
}
