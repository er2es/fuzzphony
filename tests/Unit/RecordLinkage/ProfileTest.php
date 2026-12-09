<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\RecordLinkage\Attribute\AsLinkProfile;
use Fuzzphony\RecordLinkage\Compare\IdentifierComparator;
use Fuzzphony\RecordLinkage\Compare\PersonNameComparator;
use Fuzzphony\RecordLinkage\Definition\Block;
use Fuzzphony\RecordLinkage\Definition\Comparator as C;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\Dedupe;
use Fuzzphony\RecordLinkage\Definition\LinkProfile;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistryFactory;
use Fuzzphony\RecordLinkage\Definition\ProfileValidator;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Scoring\MatchThresholds;
use Fuzzphony\RecordLinkage\Scoring\Model;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProfileTest extends TestCase
{
    private function person(): ProfileDefinition
    {
        return (new LinkProfile('person', 'people'))
            ->locales('hu', 'en')
            ->compare('name', C::personName()->alsoAgainst('birth_name'))
            ->compare('mother', C::personName())
            ->compare('birth_date', C::date())
            ->compare('tax_id', C::identifier('hu.tax_id'))
            ->block('tax_id')
            ->block('birth_date', swapped: true, with: 'name')
            ->block('name')
            ->thresholds(match: 0.9, review: 0.4)
            ->candidates(50)
            ->dedupe(maxClusterSize: 20)
            ->granted('ROLE_LINK')
            ->build();
    }

    private function index(): IndexDefinition
    {
        return IndexDefinition::builder('people')->fromTable('p')
            ->field('name', 'A', fuzzy: true)->field('birth_name', 'B', fuzzy: true)->field('mother', 'C', fuzzy: true)->field('plain', 'C')
            ->filter('birth_date', 'date')->filter('tax_id', 'string')->filter('age', 'int')
            ->build();
    }

    /** @param list<string> $expected */
    private static function assertProblems(\Closure $make, array $expected): void
    {
        try {
            $make();
            self::fail('expected InvalidDefinition');
        } catch (InvalidDefinition $e) {
            foreach ($expected as $part) {
                self::assertStringContainsString($part, $e->getMessage());
            }
        }
    }

    public function testTheBuilderIsTheSpecsApi(): void
    {
        $p = $this->person();

        self::assertSame(['hu', 'en'], $p->locales);
        self::assertSame(['name', 'mother', 'birth_date', 'tax_id'], $p->fields());
        self::assertSame('birth_name', $p->compare['name']->alsoAgainst);
        self::assertSame('hu.tax_id', $p->compare['tax_id']->scheme);
        self::assertSame(['tax_id', 'birth_date', 'name'], array_map(static fn(Block $b): string => $b->key, $p->blocks));
        self::assertTrue($p->blocks[1]->swapped);
        self::assertSame('name', $p->blocks[1]->with);
        self::assertSame(0.9, $p->thresholds->match);
        self::assertSame(50, $p->candidates);
        self::assertSame(20, $p->dedupe?->maxClusterSize);
        self::assertSame('ROLE_LINK', $p->granted);
        self::assertTrue($p->trigramIndex, 'on by default with a text pass');
        self::assertFalse(ProfileLoader::fromArray('m', ['index' => 'i', 'locales' => ['hu'], 'compare' => ['a' => 'exact'], 'block' => ['a']])->trigramIndex, 'no text pass, nothing to index');
        self::assertFalse((new LinkProfile('p', 'i'))->locales('hu')->compare('name', C::personName())->block('name')->trigramIndex(false)->build()->trigramIndex);
        self::assertSame(['name'], $p->textBlockKeys());
        self::assertTrue((new LinkProfile('p', 'i'))->locales('hu')->compare('name', C::personName())->block('name')->block('name')->trigramIndex()->build()->trigramIndex);
    }

    public function testTheComparatorKindsAndTheirDefaults(): void
    {
        self::assertSame(
            [C::PERSON_NAME, C::COMPANY_NAME, C::DATE, C::PLACE, C::STRING, C::EXACT, C::IDENTIFIER],
            array_map(static fn(C $c): string => $c->type, [C::personName(), C::companyName(), C::date(), C::place(), C::string(), C::exact(), C::identifier()]),
        );
        self::assertSame('generic', C::identifier()->scheme);
        self::assertSame(C::TYPES, [C::PERSON_NAME, C::COMPANY_NAME, C::DATE, C::PLACE, C::STRING, C::EXACT, C::IDENTIFIER]);
    }

    public function testAlsoAgainstIsForPersonNames(): void
    {
        self::assertProblems(static fn() => C::date()->alsoAgainst('x'), ['alsoAgainst() is for person_name comparators, not date']);
    }

    public function testTheDefinitionChecksItsStructureAndListsEverything(): void
    {
        self::assertProblems(
            static fn() => new ProfileDefinition('Bad Name', '', [], [], [], candidates: 0),
            ['the profile name "Bad Name"', 'needs an index', 'compare at least one field', 'at least one locale', 'at least one block()', 'candidates must be at least 1'],
        );
        self::assertProblems(
            static fn() => new ProfileDefinition('p', 'i', ['name' => C::personName(), 'born' => C::date(), 'city' => C::place()], ['hu'], [new Block('nmae'), new Block('name', with: 'name'), new Block('city', swapped: true), new Block('born', with: 'zzzz_far')]),
            ['block "nmae" is not a compared field (did you mean "name"?); compared: name, born, city', 'cannot be combined with itself', 'block "city": swapped is for date', 'block "zzzz_far" is not a compared field; compared'],
        );
        self::assertProblems(
            static fn() => new ProfileDefinition('p', 'i', ['name' => C::personName(), 'born' => C::date()], ['hu'], [new Block('name', with: 'born')]),
            ['block "name": with "born" must be a text comparator'],
        );
        self::assertProblems(
            static fn() => new ProfileDefinition('p', 'i', ['born' => C::date()], ['hu'], [new Block('born')], trigramIndex: true),
            ['trigram_index: the profile has no text block'],
        );
    }

    public function testDedupeChecksItsNumbers(): void
    {
        self::assertProblems(static fn() => new Dedupe(1, 1.0, 1, 'drop'), ['max_cluster_size must be at least 2', 'veto must be between 0 and 1', 'block_cap must be at least 2', 'on_change must be "keep" or "suspend"']);
        self::assertSame(0.5, (new Dedupe())->veto);
        self::assertSame(500, (new Dedupe())->blockCap);
        self::assertSame(Dedupe::KEEP, (new Dedupe())->onChange);
        $p = ProfileLoader::fromArray('m', ['index' => 'i', 'locales' => ['hu'], 'compare' => ['a' => 'exact'], 'block' => ['a'], 'dedupe' => ['block_cap' => 40, 'on_change' => 'suspend']]);
        self::assertNotNull($p->dedupe);
        self::assertSame(40, $p->dedupe->blockCap);
        self::assertSame(Dedupe::SUSPEND, $p->dedupe->onChange);
    }

    public function testTheArrayLoaderReadsTheYamlShape(): void
    {
        $p = ProfileLoader::fromArray('company', [
            'index' => 'companies',
            'locales' => ['hu', 'en'],
            'compare' => ['name' => ['comparator' => 'company_name'], 'tax_number' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_number'], 'city' => 'place', 'who' => ['comparator' => 'person_name', 'also_against' => 'b']],
            'block' => ['tax_number', ['key' => 'name', 'swapped' => false, 'with' => 'city']],
            'thresholds' => ['match' => 0.9, 'review' => 0.5],
            'candidates' => 10,
            'granted' => 'ROLE_X',
            'dedupe' => ['max_cluster_size' => 5, 'veto' => 0.02],
        ]);

        self::assertSame('companies', $p->index);
        self::assertSame('hu.tax_number', $p->compare['tax_number']->scheme);
        self::assertSame(C::PLACE, $p->compare['city']->type);
        self::assertSame('b', $p->compare['who']->alsoAgainst);
        self::assertSame('city', $p->blocks[1]->with);
        self::assertSame(0.9, $p->thresholds->match);
        self::assertSame(10, $p->candidates);
        self::assertSame(5, $p->dedupe?->maxClusterSize);
        self::assertSame('ROLE_X', $p->granted);

        $minimal = ProfileLoader::fromArray('m', ['index' => 'i', 'locales' => ['hu'], 'compare' => ['a' => 'exact'], 'block' => ['a'], 'dedupe' => true]);
        self::assertSame(ProfileDefinition::DEFAULT_CANDIDATES, $minimal->candidates);
        self::assertSame(50, $minimal->dedupe?->maxClusterSize);
        self::assertNull(ProfileLoader::fromArray('m', ['index' => 'i', 'locales' => ['hu'], 'compare' => ['a' => 'exact'], 'block' => ['a'], 'dedupe' => false])->dedupe);
        self::assertSame(0.99, $minimal->thresholds->match);
        self::assertTrue(ProfileLoader::fromArray('m', ['index' => 'i', 'locales' => ['hu'], 'compare' => ['a' => 'string'], 'block' => ['a'], 'trigram_index' => true])->trigramIndex);
    }

    /** @return iterable<string, array{array<array-key, mixed>, string}> */
    public static function brokenConfigs(): iterable
    {
        $ok = ['index' => 'i', 'locales' => ['hu'], 'compare' => ['a' => 'exact'], 'block' => ['a']];

        yield 'unknown key' => [$ok + ['blok' => 1], 'unknown key "blok" (did you mean "block"?)'];
        yield 'no index' => [['index' => ''] + $ok, 'index: the name of the index'];
        yield 'index not string' => [['index' => 5] + $ok, 'index: the name of the index'];
        yield 'bad locale' => [['locales' => [5]] + $ok, 'every entry must be a locale code'];
        yield 'locales not list' => [['locales' => 'hu'] + $ok, 'locales: must be a list'];
        yield 'compare not map' => [['compare' => 'a'] + $ok, 'compare: must be a map'];
        yield 'compare entry' => [['compare' => ['a' => 5]] + $ok, 'compare.a: must be a comparator name'];
        yield 'unknown comparator' => [['compare' => ['a' => ['comparator' => 'persn_name']]] + $ok, 'compare.a: unknown comparator "persn_name" (did you mean "person_name"?)'];
        yield 'no comparator' => [['compare' => ['a' => ['scheme' => 'x']]] + $ok, 'compare.a: unknown comparator (none given)'];
        yield 'unknown option' => [['compare' => ['a' => ['comparator' => 'identifier', 'shceme' => 'x']]] + $ok, 'unknown option "shceme" for identifier (did you mean "scheme"?)'];
        yield 'option type' => [['compare' => ['a' => ['comparator' => 'identifier', 'scheme' => '']]] + $ok, '"scheme" must be a non-empty string'];
        yield 'block entry' => [['block' => [5]] + $ok, 'block.0: a compared field name, or a map'];
        yield 'block option' => [['block' => [['key' => 'a', 'swap' => true]]] + $ok, 'block.0: unknown option "swap" (did you mean "swapped"?)'];
        yield 'block swapped type' => [['block' => [['key' => 'a', 'swapped' => 'yes']]] + $ok, 'swapped must be true or false'];
        yield 'block with type' => [['block' => [['key' => 'a', 'with' => 3]]] + $ok, 'with must be a compared field name'];
        yield 'thresholds order' => [['thresholds' => ['match' => 0.4, 'review' => 0.6]] + $ok, 'thresholds need 0 < review <= match < 1'];
        yield 'thresholds type' => [['thresholds' => ['match' => 'x']] + $ok, 'match and review must be numbers'];
        yield 'thresholds not map' => [['thresholds' => 0.9] + $ok, 'thresholds: must be a map'];
        yield 'candidates type' => [['candidates' => 'many'] + $ok, 'candidates: must be an integer'];
        yield 'granted type' => [['granted' => 5] + $ok, 'granted: must be a Symfony authorization attribute'];
        yield 'dedupe type' => [['dedupe' => 5] + $ok, 'dedupe: must be false, true or a map'];
        yield 'dedupe key' => [['dedupe' => ['max_size' => 5]] + $ok, 'dedupe: unknown key "max_size"'];
        yield 'dedupe number type' => [['dedupe' => ['veto' => 'x']] + $ok, 'max_cluster_size and block_cap must be integers, veto a number'];
        yield 'dedupe range' => [['dedupe' => ['veto' => 2]] + $ok, 'veto must be between 0 and 1'];
        yield 'trigram_index type' => [['trigram_index' => 'yes'] + $ok, 'trigram_index: must be true or false'];
    }

    /** @param array<array-key, mixed> $config */
    #[DataProvider('brokenConfigs')]
    public function testTheArrayLoaderListsTheProblemWithAHint(array $config, string $expected): void
    {
        self::assertProblems(static fn() => ProfileLoader::fromArray('p', $config), [$expected, 'linkage profile p']);
    }

    public function testTheLoaderCollectsSeveralProblemsInOneException(): void
    {
        self::assertProblems(static fn() => ProfileLoader::fromArray('p', ['locales' => 'hu', 'candidates' => 'x', 'zzzz' => 1]), ['unknown key "zzzz"', 'index: the name', 'locales: must be a list', 'candidates: must be an integer']);
    }

    public function testANullSectionIsEmpty(): void
    {
        self::assertProblems(static fn() => ProfileLoader::fromArray('p', ['index' => 'i', 'locales' => null, 'compare' => null, 'block' => null]), ['at least one locale']);
    }

    public function testAProfileClassIsLoadedLikeAnIndexDefinitionClass(): void
    {
        $p = ProfileLoader::fromInstance(new AttributedProfile());

        self::assertSame('tiny', $p->name);
        self::assertSame('people', $p->index);
        self::assertSame(['name'], $p->fields());
    }

    public function testAClassWithoutTheAttributeOrBuildIsRefused(): void
    {
        self::assertProblems(static fn() => ProfileLoader::fromInstance(new \stdClass()), ['has no #[AsLinkProfile] attribute']);
        self::assertProblems(static fn() => ProfileLoader::fromInstance(new NoBuildProfile()), ['has no build(LinkProfile $profile): void method']);
    }

    public function testTheValidatorAcceptsASoundProfile(): void
    {
        self::assertSame([], ProfileValidator::problems($this->person(), $this->index()));
    }

    /**
     * @param array<string, C> $compare
     * @param list<Block>|null $blocks
     * @param list<string> $locales
     */
    private static function over(array $compare, ?array $blocks = null, array $locales = ['hu']): ProfileDefinition
    {
        return new ProfileDefinition('p', 'people', $compare, $locales, $blocks ?? [new Block((string) array_key_first($compare))]);
    }

    /** @return iterable<string, array{ProfileDefinition, string}> */
    public static function indexMismatches(): iterable
    {

        yield 'text on a filter' => [self::over(['tax_id' => C::personName()]), 'compare.tax_id: person_name reads the normalised text of a fuzzy field, "tax_id" is a filter'];
        yield 'text on non-fuzzy' => [self::over(['plain' => C::place()]), '"plain" is not fuzzy: place needs fuzzy: true (it reads z_plain)'];
        yield 'text on unknown' => [self::over(['nmae' => C::companyName()]), '"nmae" is not a field or filter of index "people" (did you mean "name"?); usable: name, birth_name'];
        yield 'date on a text field' => [self::over(['name' => C::date()]), 'date reads a date filter, "name" is a text field'];
        yield 'date on int filter' => [self::over(['age' => C::date()]), 'date needs a date filter, "age" is a int'];
        yield 'date unknown' => [self::over(['birth_dat' => C::date()]), '"birth_dat" is not a field or filter of index "people" (did you mean "birth_date"?); usable: birth_date'];
        yield 'identifier on non-fuzzy' => [self::over(['plain' => C::exact()]), '"plain" is not fuzzy: add fuzzy: true, or compare a filter'];
        yield 'identifier unknown' => [self::over(['zzzzzzzz' => C::identifier()]), '"zzzzzzzz" is not a field or filter of index "people"; usable: name, birth_name, mother, birth_date, tax_id, age'];
        yield 'also against' => [self::over(['name' => C::personName()->alsoAgainst('plain')]), 'alsoAgainst "plain" is not a fuzzy field of index "people"'];
        yield 'unknown scheme' => [self::over(['tax_id' => C::identifier('hu.tax_idd')]), 'compare.tax_id: unknown scheme "hu.tax_idd" (did you mean "hu.tax_id"?)'];
        yield 'unknown locale' => [self::over(['name' => C::personName()], null, ['xx']), 'locale pack xx: no pack file found'];
    }

    #[DataProvider('indexMismatches')]
    public function testTheValidatorNamesWhatTheIndexLacks(ProfileDefinition $profile, string $expected): void
    {
        $problems = ProfileValidator::problems($profile, $this->index());

        self::assertContains(true, array_map(static fn(string $p): bool => str_contains($p, $expected), $problems), implode("\n", $problems));
    }

    public function testManyAndGrantedAreRefused(): void
    {
        $index = IndexDefinition::builder('people')->fromTable('p')
            ->field('name', 'A', fuzzy: true, granted: 'ROLE_HR')
            ->field('alias', 'B', fuzzy: true, many: ['from' => 'a', 'key' => 'person_id', 'column' => 'alias'])
            ->build();
        $profile = new ProfileDefinition('p', 'people', ['name' => C::personName(), 'alias' => C::personName()], ['hu'], [new Block('name')]);

        $problems = implode("\n", ProfileValidator::problems($profile, $index));

        self::assertStringContainsString('compare.name: "name" has granted: restricted identifiers belong in a separate index', $problems);
        self::assertStringContainsString('compare.alias: "alias" is a many field/filter', $problems);
    }

    public function testAGrantedAlsoAgainstFieldIsRefused(): void
    {
        $index = IndexDefinition::builder('people')->fromTable('p')
            ->field('name', 'A', fuzzy: true)
            ->field('birth', 'B', fuzzy: true, granted: 'ROLE_X')
            ->build();
        $spec = C::personName()->alsoAgainst('birth');
        $profile = new ProfileDefinition('p', 'people', ['name' => $spec], ['hu'], [new Block('name')]);

        self::assertContains('compare.name: alsoAgainst "birth" has granted: restricted identifiers belong in a separate index, linkage uses only what the searcher may see', ProfileValidator::problems($profile, $index));
    }

    public function testAMissingIndexIsReportedWithAHint(): void
    {
        self::assertSame(['the index "peple" does not exist (did you mean "people"?)'], ProfileValidator::problems(new ProfileDefinition('p', 'peple', ['name' => C::personName()], ['hu'], [new Block('name')]), null, [], ['people']));
    }

    public function testTheComparatorsAreBuiltForThePack(): void
    {
        $pack = PackLoader::load(['hu', 'en']);
        $built = ComparatorFactory::build(new ProfileDefinition('p', 'i', [
            'a' => C::personName(), 'b' => C::companyName(), 'c' => C::date(), 'd' => C::place(), 'e' => C::string(), 'f' => C::exact(), 'g' => C::identifier('hu.tax_id'),
        ], ['hu'], [new Block('a')]), $pack);

        self::assertInstanceOf(PersonNameComparator::class, $built['a']);
        self::assertInstanceOf(IdentifierComparator::class, $built['g']);
        self::assertCount(7, $built);
    }

    public function testAModelIsCheckedAgainstTheComparators(): void
    {
        $pack = PackLoader::load(['hu']);
        $comparators = ComparatorFactory::build(new ProfileDefinition('p', 'i', ['name' => C::personName(), 'born' => C::date()], ['hu'], [new Block('name')]), $pack);

        self::assertSame([], ProfileValidator::modelProblems($comparators, Model::fromPriors($comparators)));

        $bad = new Model(0.1, [
            'nmae' => ['exact' => [0.5, 0.5]],
            'name' => ['exakt' => [0.5, 0.5], 'missing' => [0.5, 0.5]],
        ]);
        $problems = implode("\n", ProfileValidator::modelProblems($comparators, $bad));

        self::assertStringContainsString('the model has field "nmae", the profile does not (did you mean "name"?)', $problems);
        self::assertStringContainsString('field "name": unknown level "exakt" (did you mean "exact"?)', $problems);
        self::assertStringContainsString('field "name": unknown level "missing"', $problems);
        self::assertStringContainsString('field "name": the model has no m/u for level "exact"', $problems);
        self::assertStringContainsString('the profile compares "born", the model has no parameters for it', $problems);
    }

    public function testTheRegistryRegistersLooksUpAndRefusesDuplicates(): void
    {
        $indexes = new IndexRegistry();
        $indexes->register($this->index());
        $registry = new ProfileRegistry($indexes, ['/x']);
        $registry->register($this->person(), 'class A');

        self::assertTrue($registry->has('person'));
        self::assertFalse($registry->has('nobody'));
        self::assertSame('people', $registry->get('person')->index);
        self::assertSame(['person'], array_keys($registry->all()));
        self::assertSame(['/x'], $registry->localePaths());
        $again = $this->person();
        self::assertProblems(static fn() => $registry->register($again, 'YAML'), ['defined twice: by class A and by YAML']);
        self::assertProblems(static fn() => $registry->get('persn'), ['unknown profile "persn" (did you mean "person"?); profiles: person']);
        self::assertProblems(static fn() => (new ProfileRegistry($indexes))->get('x'), ['profiles: (none)']);
    }

    public function testTheRegistryListsEveryProblemOfAProfileWithItsOrigin(): void
    {
        $indexes = new IndexRegistry();
        $indexes->register($this->index());
        $bad = new ProfileDefinition('p', 'people', ['plain' => C::place(), 'age' => C::date()], ['hu'], [new Block('plain')]);

        self::assertProblems(static fn() => (new ProfileRegistry($indexes))->register($bad, 'YAML'), ['linkage profile p (YAML)', 'compare.plain', 'compare.age']);
        self::assertProblems(static fn() => (new ProfileRegistry($indexes))->register(new ProfileDefinition('p', 'peple', ['a' => C::exact()], ['hu'], [new Block('a')]), 'YAML'), ['the index "peple" does not exist (did you mean "people"?)']);
    }

    public function testTheFactoryReadsClassesAndYaml(): void
    {
        $indexes = new IndexRegistry();
        $indexes->register($this->index());
        $registry = ProfileRegistryFactory::create($indexes, ['y' => ['index' => 'people', 'locales' => ['hu'], 'compare' => ['name' => 'person_name'], 'block' => ['name']]], [], [new AttributedProfile()]);

        self::assertSame(['tiny', 'y'], array_keys($registry->all()));
        self::assertEquals(new MatchThresholds(), $registry->get('y')->thresholds);
        self::assertSame([], array_keys(ProfileRegistryFactory::create($indexes)->all()));
    }
}

#[AsLinkProfile('tiny', index: 'people')]
final class AttributedProfile
{
    public function build(LinkProfile $p): void
    {
        $p->locales('hu')->compare('name', C::personName())->block('name');
    }
}

#[AsLinkProfile('nb', index: 'people')]
final class NoBuildProfile {}
