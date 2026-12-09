<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\RecordLinkage\Compare\Comparison;
use Fuzzphony\RecordLinkage\Compare\DateComparator;
use Fuzzphony\RecordLinkage\Compare\IdentifierComparator;
use Fuzzphony\RecordLinkage\Compare\IdSchemes;
use Fuzzphony\RecordLinkage\Compare\PersonNameComparator;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Scoring\MatchThresholds;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Scoring\Scorer;
use Fuzzphony\RecordLinkage\Scoring\Verdict;
use PHPUnit\Framework\TestCase;

final class ScoringTest extends TestCase
{
    private function model(float $lambda = 0.5): Model
    {
        return new Model($lambda, [
            'name' => ['exact' => [0.8, 0.01], 'disagree' => [0.2, 0.99]],
            'born' => ['exact' => [0.5, 0.0625], 'disagree' => [0.5, 0.9375]],
        ]);
    }

    public function testWeightsAreLog2OfTheBayesFactor(): void
    {
        $score = (new Scorer($this->model()))->score(['name' => new Comparison('exact', 1.0), 'born' => new Comparison('exact')]);

        self::assertEqualsWithDelta(log(80, 2), $score->fields[0]->weight, 1e-12);
        self::assertEqualsWithDelta(3.0, $score->fields[1]->weight, 1e-12, '0.5 / 0.0625 = 8 = 2^3 bits');
        self::assertEqualsWithDelta(log(80, 2) + 3.0, $score->weight, 1e-12, 'lambda 0.5 adds 0 bits');
        self::assertEqualsWithDelta(1.0 / (1.0 + 1.0 / (80 * 8)), $score->probability, 1e-12);
    }

    public function testSimilarityIsTheEvidenceAsAShareOfTheProbeScoredAgainstItself(): void
    {
        $scorer = new Scorer($this->model(0.2));
        $self = $scorer->score(['name' => new Comparison('exact'), 'born' => new Comparison('exact')]);
        $half = $scorer->score(['name' => new Comparison('exact'), 'born' => new Comparison('disagree')]);
        $none = $scorer->score(['name' => new Comparison('disagree'), 'born' => new Comparison('disagree')]);

        self::assertSame(1.0, $scorer->similarity($self, $self), 'an identical record is 100 %');
        self::assertEqualsWithDelta((log(80, 2) + log(0.5 / 0.9375, 2)) / (log(80, 2) + 3.0), $scorer->similarity($half, $self), 1e-12);
        self::assertSame(0.0, $scorer->similarity($none, $self), 'negative evidence is 0');
        self::assertSame(0.0, $scorer->similarity($self, $scorer->score([])), 'no probe value: nothing to compare');
        $missingBorn = $scorer->score(['name' => new Comparison('exact'), 'born' => Comparison::missing('unparsable')]);
        self::assertSame(1.0, $scorer->similarity($self, $missingBorn), 'a field the probe cannot rate adds to neither side');
        self::assertSame(1.0, $scorer->similarity($missingBorn, $missingBorn));
        self::assertSame(1.0, $scorer->similarity($missingBorn, $self), 'a field missing on the candidate does not lower it (no disagreement)');
        self::assertSame(0.0, $scorer->similarity($scorer->score([]), $self), 'nothing comparable');
        self::assertSame([2, 1, 1, 0, 2], [$scorer->compared($self, $self), $scorer->compared($missingBorn, $self), $scorer->compared($self, $missingBorn), $scorer->compared($scorer->score([]), $self), $scorer->compared($half, $self)], 'coverage');
    }

    public function testAnIdenticalRecordIsAHundredPercentForACommonAndARareValue(): void
    {
        $model = new Model(0.1, ['name' => ['exact' => [0.9, 0.01], 'rare' => [0.9, 0.0001], 'disagree' => [0.1, 0.99]]], ['name' => ['kovacs' => 0.1]]);
        $scorer = new Scorer($model);
        foreach ([new Comparison('exact', null, 'kovacs'), new Comparison('exact')] as $comparison) {
            $self = $scorer->score(['name' => $comparison]);
            self::assertSame(1.0, $scorer->similarity($self, $self), 'the best level of the model is never the yardstick');
        }
    }

    public function testThePriorIsLog2OfTheOdds(): void
    {
        self::assertEqualsWithDelta(-2.0, (new Model(0.2, ['a' => ['x' => [0.5, 0.5]]]))->priorWeight(), 1e-12);
        $score = (new Scorer($this->model(0.2)))->score([]);

        self::assertEqualsWithDelta(-2.0, $score->weight, 1e-12);
        self::assertEqualsWithDelta(0.2, $score->probability, 1e-12, 'no evidence at all gives the prior');
    }

    public function testAMissingFieldIsNeutral(): void
    {
        $scorer = new Scorer($this->model());
        $with = $scorer->score(['name' => new Comparison('exact'), 'born' => Comparison::missing('unparsable')]);
        $without = $scorer->score(['name' => new Comparison('exact')]);

        self::assertSame($without->weight, $with->weight);
        self::assertSame('missing', $with->fields[1]->level);
        self::assertSame([0.0, 1.0, 1.0, 'unparsable'], [$with->fields[1]->weight, $with->fields[1]->m, $with->fields[1]->u, $with->fields[1]->note]);
    }

    public function testDisagreementIsNegativeEvidence(): void
    {
        $score = (new Scorer($this->model()))->score(['name' => new Comparison('disagree'), 'born' => new Comparison('disagree')]);

        self::assertLessThan(0.0, $score->fields[0]->weight);
        self::assertLessThan(0.5, $score->probability);
    }

    public function testProbabilityIsStableForExtremeWeights(): void
    {
        self::assertSame(1.0, Scorer::probability(5000.0));
        self::assertSame(0.0, Scorer::probability(-5000.0));
        self::assertSame(0.5, Scorer::probability(0.0));
        self::assertEqualsWithDelta(0.9990243902, Scorer::probability(10.0), 1e-9);
        self::assertEqualsWithDelta(0.0009756098, Scorer::probability(-10.0), 1e-9);
        self::assertEqualsWithDelta(1.0, Scorer::probability(40.0) + Scorer::probability(-40.0), 1e-12, 'symmetric');
    }

    public function testEstimatesBelowTheFloorAreClamped(): void
    {
        $model = new Model(0.5, ['a' => ['hit' => [0.9, 1e-12], 'miss' => [1e-12, 0.9]]]);

        $hit = $model->explain('a', new Comparison('hit'));
        self::assertSame(Model::MIN, $hit->u);
        self::assertEqualsWithDelta(log(0.9 / 1e-6, 2), $hit->weight, 1e-12);
        $miss = $model->explain('a', new Comparison('miss'));
        self::assertSame(Model::MIN, $miss->m);
        self::assertTrue(is_finite($miss->weight));
    }

    public function testExplanationCarriesEverythingTheUiNeeds(): void
    {
        $field = (new Model(0.5, ['name' => ['exact' => [0.8, 0.01]]]))->explain('name', new Comparison('exact', 0.93, 'married_name'));

        self::assertSame(['name', 'exact', 0.8, 0.01, 0.93, 'married_name'], [$field->name, $field->level, $field->m, $field->u, $field->similarity, $field->note]);
        self::assertSame(['name' => 'name', 'level' => 'exact', 'weight' => log(80, 2), 'm' => 0.8, 'u' => 0.01, 'similarity' => 0.93, 'note' => 'married_name'], $field->toArray());
        self::assertSame($field->toArray(), $field->jsonSerialize());
    }

    public function testScoreSerialises(): void
    {
        $score = (new Scorer($this->model()))->score(['name' => new Comparison('exact')]);
        $array = $score->toArray();

        self::assertSame(['weight', 'probability', 'fields'], array_keys($array));
        self::assertCount(2, $array['fields']);
        self::assertSame($array, $score->jsonSerialize());
        self::assertJson((string) json_encode($score));
    }

    public function testFieldsComeInModelOrderWhateverTheInputOrder(): void
    {
        $score = (new Scorer($this->model()))->score(['born' => new Comparison('exact'), 'name' => new Comparison('exact')]);

        self::assertSame(['name', 'born'], array_map(static fn($f): string => $f->name, $score->fields));
    }

    public function testUnknownFieldsAndLevelsAreRefused(): void
    {
        $scorer = new Scorer($this->model());
        try {
            $scorer->score(['nope' => new Comparison('exact')]);
            self::fail('expected InvalidDefinition');
        } catch (InvalidDefinition $e) {
            self::assertStringContainsString('no parameters for field "nope"', $e->getMessage());
        }
        $this->expectException(InvalidDefinition::class);
        $this->expectExceptionMessageMatches('/field "name" has no level "almost"/');
        $scorer->score(['name' => new Comparison('almost')]);
    }

    public function testModelValidation(): void
    {
        foreach ([
            [0.0, ['a' => ['x' => [0.5, 0.5]]], 'lambda'],
            [1.0, ['a' => ['x' => [0.5, 0.5]]], 'lambda'],
            [0.5, ['a' => []], 'has no levels'],
            [0.5, ['a' => ['x' => [0.0, 0.5]]], 'm and u must be in (0, 1]'],
            [0.5, ['a' => ['x' => [0.5, 1.5]]], 'm and u must be in (0, 1]'],
        ] as [$lambda, $params, $message]) {
            try {
                new Model($lambda, $params);
                self::fail('expected InvalidDefinition for ' . $message);
            } catch (InvalidDefinition $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testThresholdsAndVerdicts(): void
    {
        $t = new MatchThresholds(match: 0.95, review: 0.5);

        self::assertSame(Verdict::Match, $t->verdict(0.95));
        self::assertSame(Verdict::Match, $t->verdict(0.999));
        self::assertSame(Verdict::Review, $t->verdict(0.9499));
        self::assertSame(Verdict::Review, $t->verdict(0.5));
        self::assertSame(Verdict::NonMatch, $t->verdict(0.4999));
        self::assertSame('non_match', Verdict::NonMatch->value);
        self::assertSame(Verdict::Match, (new MatchThresholds(0.5, 0.5))->verdict(0.5));
        foreach ([[0.5, 0.0], [0.5, 0.6], [1.0, 0.5], [0.9, -0.1]] as [$match, $review]) {
            try {
                new MatchThresholds($match, $review);
                self::fail('expected InvalidDefinition');
            } catch (InvalidDefinition $e) {
                self::assertStringContainsString('0 < review <= match < 1', $e->getMessage());
            }
        }
    }

    public function testEndToEndWithThePriorsOfRealComparators(): void
    {
        $pack = PackLoader::load(['hu', 'en']);
        $comparators = [
            'name' => new PersonNameComparator($pack),
            'born' => new DateComparator($pack),
            'tax_id' => new IdentifierComparator((new IdSchemes($pack))->get('hu.tax_id')),
        ];
        $scorer = new Scorer(Model::fromPriors($comparators, 0.05));
        $compare = static fn(string $name, string $born, string $tax, string $cName, string $cBorn, string $cTax): \Fuzzphony\RecordLinkage\Scoring\Score => $scorer->score([
            'name' => $comparators['name']->compare($name, $cName),
            'born' => $comparators['born']->compare($born, $cBorn),
            'tax_id' => $comparators['tax_id']->compare($tax, $cTax),
        ]);

        $same = $compare('Kovács Pista', '1975-03-12', '8123456786', 'Kovács István', '1975-12-03', '8123456786');
        self::assertGreaterThan(0.999, $same->probability);
        self::assertSame(['nickname', 'swapped', 'exact_valid'], array_map(static fn($f): string => $f->level, $same->fields));

        $other = $compare('Kovács János', '1975-03-12', '', 'Tóth Péter', '1980-07-28', '');
        self::assertLessThan(0.001, $other->probability);
        self::assertSame('missing', $other->fields[2]->level);

        $nameOnly = $compare('Kovács János', '', '', 'Kovács János', '', '');
        self::assertGreaterThan($other->probability, $nameOnly->probability);
        self::assertLessThan(0.999, $nameOnly->probability, 'a name alone is strong but not conclusive');
    }

    public function testUnknownSchemeGetsAClosestHint(): void
    {
        $this->expectException(InvalidDefinition::class);
        $this->expectExceptionMessageMatches('/did you mean "hu\.tax_id"/');
        (new IdSchemes(PackLoader::load(['hu'])))->get('hu.tax_idd');
    }
}
