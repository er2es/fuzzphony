<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\RecordLinkage\Compare\Comparison;
use Fuzzphony\RecordLinkage\Compare\DateComparator;
use Fuzzphony\RecordLinkage\Compare\IdentifierComparator;
use Fuzzphony\RecordLinkage\Compare\IdSchemes;
use Fuzzphony\RecordLinkage\Compare\PersonNameComparator;
use Fuzzphony\RecordLinkage\Definition\Comparator as C;
use Fuzzphony\RecordLinkage\Definition\LinkProfile;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\Rule;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Scoring\FieldComparison;
use Fuzzphony\RecordLinkage\Scoring\MatchThresholds;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Scoring\RuleSet;
use Fuzzphony\RecordLinkage\Scoring\Score;
use Fuzzphony\RecordLinkage\Scoring\Scorer;
use Fuzzphony\RecordLinkage\Scoring\Verdict;
use PHPUnit\Framework\TestCase;

/** The scoring rules (bonus / penalty, hard evidence, veto), the double-counting guard and the probe's birth name as evidence once. */
final class ScoringRulesTest extends TestCase
{
    /** @param array<string, Rule> $rules */
    private function profile(array $rules = []): ProfileDefinition
    {
        $p = (new LinkProfile('person', 'people'))->locales('hu', 'en')
            ->compare('name', C::personName()->alsoAgainst('birth_name'))
            ->compare('mother', C::personName())
            ->compare('born', C::date())
            ->compare('tax', C::identifier('hu.tax_id'))
            ->block('name');
        foreach ($rules as $name => $rule) {
            $p->rule($name, $rule);
        }

        return $p->build();
    }

    private function model(): Model
    {
        return new Model(0.5, [
            'name' => ['exact' => [0.8, 0.01], 'family_only' => [0.1, 0.05], 'disagree' => [0.1, 0.94]],
            'mother' => ['exact' => [0.9, 0.01], 'disagree' => [0.1, 0.99]],
            'born' => ['exact' => [0.9, 0.001], 'disagree' => [0.1, 0.999]],
            'tax' => ['exact_valid' => [0.9, 0.01], 'disagree' => [0.1, 0.99]],
        ]);
    }

    /** @param array<string, Comparison> $c */
    private function score(ProfileDefinition $profile, array $c, MatchThresholds $t = new MatchThresholds()): Score
    {
        return RuleSet::of($profile, $t)->apply((new Scorer($this->model()))->score($c), $c);
    }

    /** @return list<string> */
    private static function ruleLines(Score $s): array
    {
        return array_values(array_map(static fn(FieldComparison $f): string => $f->name . '/' . $f->level, array_filter($s->fields, static fn(FieldComparison $f): bool => str_starts_with($f->name, 'rule:'))));
    }

    private static function assertLinesAddUp(Score $s): void
    {
        self::assertEqualsWithDelta($s->weight, array_sum(array_map(static fn(FieldComparison $f): float => $f->weight, $s->fields)), 1e-9, 'prior 0 bits at lambda 0.5: the lines add up to the total');
        self::assertEqualsWithDelta(Scorer::probability($s->weight), $s->probability, 1e-12);
    }

    public function testNoRulesLeavesTheScoreAlone(): void
    {
        $c = ['name' => new Comparison('exact'), 'born' => new Comparison('exact')];
        $plain = (new Scorer($this->model()))->score($c);

        self::assertSame($plain, RuleSet::of($this->profile(), new MatchThresholds())->apply($plain, $c));
        self::assertTrue(RuleSet::of($this->profile(), new MatchThresholds())->isEmpty());
    }

    public function testABonusAndAPenaltyAreExplainedLinesInBits(): void
    {
        $p = $this->profile([
            'triple' => new Rule(all: ['born' => ['exact'], 'mother' => ['agree']], bits: 2.5),
            'odd' => new Rule(all: ['name' => ['family_only']], bits: -4.0),
        ]);
        $plain = (new Scorer($this->model()))->score($c = ['name' => new Comparison('family_only'), 'mother' => new Comparison('exact'), 'born' => new Comparison('exact')]);
        $s = $this->score($p, $c);

        self::assertSame(['rule:triple/bonus', 'rule:odd/penalty'], self::ruleLines($s));
        self::assertEqualsWithDelta($plain->weight - 1.5, $s->weight, 1e-9);
        self::assertLinesAddUp($s);
    }

    public function testAllAnyNoneDecideWhetherARuleFires(): void
    {
        $p = $this->profile(['r' => new Rule(all: ['born' => ['exact']], any: ['mother' => ['disagree'], 'tax' => ['disagree'], 'name' => ['disagree']], anyMin: 2, none: ['tax' => ['exact_valid']], bits: -3.0)]);
        $fires = fn(Comparison ...$c): bool => self::ruleLines($this->score($p, array_filter($c, static fn(int|string $k): bool => is_string($k), \ARRAY_FILTER_USE_KEY))) !== [];

        self::assertTrue($fires(born: new Comparison('exact'), mother: new Comparison('disagree'), tax: new Comparison('disagree')));
        self::assertFalse($fires(born: new Comparison('exact'), mother: new Comparison('disagree')), 'one of any is not two');
        self::assertFalse($fires(born: new Comparison('disagree'), mother: new Comparison('disagree'), tax: new Comparison('disagree')), 'all fails');
        self::assertFalse($fires(born: new Comparison('exact'), mother: new Comparison('disagree'), name: new Comparison('disagree'), tax: new Comparison('exact_valid')), 'none blocks');
    }

    public function testAMissingOrHiddenFieldIsMissingToARule(): void
    {
        $p = $this->profile(['r' => new Rule(all: ['tax' => ['missing'], 'born' => ['present']], bits: -1.0), 'agree' => new Rule(all: ['mother' => ['agree']], bits: 1.0), 'off' => new Rule(all: ['mother' => ['disagree']], bits: -1.0)]);

        self::assertSame(['rule:r/penalty'], self::ruleLines($this->score($p, ['born' => new Comparison('exact')])), 'neither agree nor disagree fires on a missing mother');
        self::assertSame(['rule:r/penalty'], self::ruleLines($this->score($p, ['born' => new Comparison('exact'), 'tax' => Comparison::missing()])));
    }

    public function testAFloorLiftsAndACapLowersJustPastTheCutOffAndTheVetoWins(): void
    {
        $t = new MatchThresholds(0.9, 0.4);
        $floor = $this->profile(['hard' => new Rule(all: ['tax' => ['exact_valid']], floor: 'match')]);
        $weak = ['tax' => new Comparison('exact_valid'), 'name' => new Comparison('disagree'), 'mother' => new Comparison('disagree'), 'born' => new Comparison('disagree')];
        $s = $this->score($floor, $weak, $t);
        self::assertSame(Verdict::Match, $t->verdict($s->probability));
        self::assertSame(['rule:hard/floor'], self::ruleLines($s));
        self::assertLessThan(0.91, $s->probability, 'just over the cut-off');
        self::assertLinesAddUp($s);
        $strong = ['tax' => new Comparison('exact_valid'), 'name' => new Comparison('exact'), 'born' => new Comparison('exact')];
        self::assertSame([], self::ruleLines($this->score($floor, $strong, $t)), 'a floor already reached is no line');

        $cap = $this->profile(['veto' => new Rule(all: ['born' => ['exact']], cap: 'review'), 'no' => new Rule(all: ['name' => ['exact']], cap: 'non_match')]);
        $s = $this->score($cap, ['name' => new Comparison('exact'), 'born' => new Comparison('exact')], $t);
        self::assertSame(Verdict::NonMatch, $t->verdict($s->probability), 'the lowest cap wins');
        self::assertSame(['rule:veto/cap', 'rule:no/cap'], self::ruleLines($s));
        self::assertLinesAddUp($s);

        $both = $this->profile(['hard' => new Rule(all: ['tax' => ['exact_valid']], floor: 'match'), 'veto' => new Rule(all: ['name' => ['disagree']], cap: 'review')]);
        self::assertSame(Verdict::Review, $t->verdict($this->score($both, $weak, $t)->probability), 'a veto wins over hard evidence');
    }

    public function testOutcomesLevelsNotesAliasesAndYearsApart(): void
    {
        $date = new DateComparator(PackLoader::load(['hu']));
        $far = $date->compare('1950-03-01', '1983-03-01');
        self::assertSame(33.0, $far->distance);
        self::assertTrue(Rule::holds(C::DATE, $far, ['years_apart>20']));
        self::assertFalse(Rule::holds(C::DATE, $far, ['years_apart>33']));
        self::assertFalse(Rule::holds(C::DATE, $date->compare('1950-03-01', '1950-03-01'), ['years_apart>0']), 'exact has no distance');
        self::assertTrue(Rule::holds(C::DATE, $date->compare('1950-03-01', '1950-07-09'), ['disagree']), 'same_year is not an agreement');
        self::assertTrue(Rule::holds(C::DATE, $date->compare('1950-03-01', '1950-01-03'), ['agree', 'swapped_day_month']));

        $id = new IdentifierComparator((new IdSchemes(PackLoader::load(['hu'])))->get('hu.tax_number'));
        self::assertTrue(Rule::holds(C::IDENTIFIER, $id->compare('10773381-2-41', '12345676-2-42'), ['both_valid']));
        self::assertFalse(Rule::holds(C::IDENTIFIER, $id->compare('10773381-2-41', '10773381-2-41'), ['both_valid', 'disagree']));
        self::assertTrue(Rule::holds(C::IDENTIFIER, Comparison::missing(), ['missing']));
        self::assertFalse(Rule::holds(C::IDENTIFIER, Comparison::missing(), ['present', 'agree', 'disagree']));

        $name = new PersonNameComparator(PackLoader::load(['hu']));
        $initial = $name->compare('Kovács J.', 'Kovács János');
        self::assertSame(['family_only', 'given_initial'], [$initial->level, $initial->note]);
        $twin = $name->compare('Kovács Péter', 'Kovács János');
        self::assertSame(['family_only', null], [$twin->level, $twin->note]);
        self::assertTrue(Rule::holds(C::PERSON_NAME, $twin, ['disagree']), 'a shared family name alone is not an agreement');
        self::assertSame('given_initial', $name->compare('Kovács J. P.', 'Kovács János Pál')->note);
    }

    public function testTheRuleDefinitionIsValidated(): void
    {
        $bad = [
            [static fn() => new Rule(bits: 1.0), 'needs an "all" or an "any"'],
            [static fn() => new Rule(all: ['a' => ['x']]), 'needs an effect'],
            [static fn() => new Rule(all: ['a' => ['x']], bits: 31.0), 'bits must be a number between -30 and 30'],
            [static fn() => new Rule(all: ['a' => ['x']], bits: \NAN), 'bits must be'],
            [static fn() => new Rule(any: ['a' => ['x']], anyMin: 2, bits: 1.0), 'any_min must be between 1 and the number of "any" clauses (1)'],
            [static fn() => new Rule(all: ['a' => ['x']], floor: 'match', cap: 'review'), 'either hard evidence (floor) or a veto (cap)'],
            [static fn() => new Rule(all: ['a' => ['x']], floor: 'non_match'), 'floor must be one of review, match'],
            [static fn() => new Rule(all: ['a' => ['x']], cap: 'match'), 'cap must be one of non_match, review'],
            [static fn() => new Rule(all: ['a' => []], bits: 1.0), 'all.a: name at least one outcome'],
        ];
        foreach ($bad as [$make, $expected]) {
            try {
                $make();
                self::fail('expected InvalidDefinition: ' . $expected);
            } catch (InvalidDefinition $e) {
                self::assertStringContainsString($expected, $e->getMessage());
            }
        }
        try {
            $this->profile(['Bad-Name' => new Rule(all: ['nmae' => ['exact'], 'born' => ['years_apart>x', 'years_apart>12'], 'tax' => ['both_vaild']], bits: 1.0)]);
            self::fail('expected InvalidDefinition');
        } catch (InvalidDefinition $e) {
            foreach (['the rule name "Bad-Name"', 'rules.Bad-Name.all: "nmae" is not a compared field (did you mean "name"?)', 'unknown outcome "years_apart>x" for date', 'unknown outcome "both_vaild" for identifier (did you mean "both_valid"?)'] as $part) {
                self::assertStringContainsString($part, $e->getMessage());
            }
            self::assertStringNotContainsString('years_apart>12', $e->getMessage());
        }
    }

    public function testTheYamlShapeOfRules(): void
    {
        $base = ['index' => 'people', 'locales' => ['hu'], 'compare' => ['name' => 'person_name', 'born' => 'date', 'tax' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_id']], 'block' => ['name']];
        $p = ProfileLoader::fromArray('p', $base + ['rules' => [
            'twin' => ['all' => ['born' => 'exact', 'name' => ['family_only']], 'none' => ['name' => 'given_initial'], 'bits' => -12, 'cap' => 'review'],
            'hard' => ['any' => ['tax' => 'exact_valid', 'born' => 'exact'], 'any_min' => 2, 'floor' => 'match'],
        ]]);
        self::assertSame(['twin', 'hard'], array_keys($p->rules));
        self::assertSame(['born' => ['exact'], 'name' => ['family_only']], $p->rules['twin']->all);
        self::assertSame(-12.0, $p->rules['twin']->bits);
        self::assertSame(2, $p->rules['hard']->anyMin);
        self::assertSame(['born', 'name'], $p->rules['twin']->fields());

        $problems = [
            [['rules' => ['a', 'b']], 'rules: must be a map of rule name => rule'],
            [['rules' => ['r' => 'x']], 'rules.r: must be a map with all / any / none'],
            [['rules' => ['r' => ['all' => ['born' => 'exact'], 'bits' => 1, 'when' => []]]], 'rules.r: unknown key "when"'],
            [['rules' => ['r' => ['all' => ['exact'], 'bits' => 1]]], 'rules.r.all: must be a map of field => outcome(s)'],
            [['rules' => ['r' => ['all' => ['born' => [1]], 'bits' => 1]]], 'rules.r.all.born: an outcome or a list of outcomes'],
            [['rules' => ['r' => ['all' => ['born' => 'exact'], 'bits' => 'big', 'any_min' => 'x', 'cap' => 1]]], 'bits must be a number'],
            [['rules' => ['r' => ['all' => ['born' => 'exact'], 'bits' => 99]]], 'rules.r: bits must be a number between'],
        ];
        foreach ($problems as [$extra, $expected]) {
            try {
                ProfileLoader::fromArray('p', $extra + $base);
                self::fail('expected InvalidDefinition: ' . $expected);
            } catch (InvalidDefinition $e) {
                self::assertStringContainsString($expected, $e->getMessage());
            }
        }
    }

    public function testAFieldIsEvidenceOnce(): void
    {
        $cases = [
            [['name' => C::personName()->alsoAgainst('birth'), 'birth' => C::personName()], 'compare.birth: "birth" is also the also_against field of "name": a field is evidence once'],
            [['name' => C::personName()->alsoAgainst('name')], 'compare.name: also_against names the field itself'],
            [['name' => C::personName()->alsoAgainst('birth'), 'mother' => C::personName()->alsoAgainst('birth')], '"birth" is the also_against field of "name" and "mother": a field is evidence once'],
        ];
        foreach ($cases as [$compare, $expected]) {
            try {
                new ProfileDefinition('p', 'i', $compare, ['hu'], [new \Fuzzphony\RecordLinkage\Definition\Block('name')]);
                self::fail('expected InvalidDefinition: ' . $expected);
            } catch (InvalidDefinition $e) {
                self::assertStringContainsString($expected, $e->getMessage());
            }
        }
    }

    public function testTheProbesBirthNameIsEvidenceOnce(): void
    {
        $name = new PersonNameComparator(PackLoader::load(['hu']));
        // a married-name probe that carries its birth name, against the record from before the marriage
        $without = $name->compare('Kiss Anna', 'Nagy Anna');
        $with = $name->compareWithBirthName('Kiss Anna', 'Nagy Anna', 'Nagy Anna', null);
        self::assertSame('via_birth_name', $with->level);
        self::assertSame('birth_name', $with->note);
        $model = Model::fromPriors(['name' => $name]);
        self::assertGreaterThan($model->explain('name', $without)->weight, $model->explain('name', $with)->weight, 'the birth name beats the same probe without it');

        // a second marriage: both records carry the birth name
        self::assertSame('via_birth_name', $name->compareWithBirthName('Szabó Anna', 'Nagy Anna', 'Kiss Anna', 'Nagy Anna')->level);
        // the same name and birth name (an unmarried person: the birth name is a copy): the name's own level, never more
        self::assertSame('exact', $name->compareWithBirthName('Nagy Anna', 'Nagy Anna', 'Nagy Anna', 'Nagy Anna')->level);
        // no name, only the birth name
        self::assertSame('via_birth_name', $name->compareWithBirthName(null, 'Nagy Anna', 'Nagy Anna', null)->level);
        // a birth name that does not help: the name's level stays
        self::assertSame($name->compare('Kiss Anna', 'Kiss Anna')->level, $name->compareWithBirthName('Kiss Anna', 'Tóth Éva', 'Kiss Anna', null)->level);
        self::assertTrue($name->compareWithBirthName(null, 'Nagy Anna', null, null)->isMissing());
    }
}
