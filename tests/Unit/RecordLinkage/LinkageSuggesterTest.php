<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\RecordLinkage\Wizard\LinkageCandidate;
use Fuzzphony\RecordLinkage\Wizard\LinkageSuggester;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/** The wizard's opt-in linkage step: what it proposes, what it prints, and that what it prints loads. */
final class LinkageSuggesterTest extends TestCase
{
    /** @return array{index: string, locales: list<string>, compare: array<string, mixed>, block: list<string>, rules?: array<string, array<string, mixed>>} the `people` profile of a printed YAML */
    private static function profile(string $yaml): array
    {
        /** @var array{fuzzphony: array{linkage: array{profiles: array{people: array{index: string, locales: list<string>, compare: array<string, mixed>, block: list<string>, rules?: array<string, array<string, mixed>>}}}}} $parsed */
        $parsed = Yaml::parse($yaml);

        return $parsed['fuzzphony']['linkage']['profiles']['people'];
    }

    private function people(): IndexDefinition
    {
        return IndexDefinition::builder('people')->fromTable('p')
            ->field('name', 'A', fuzzy: true)->field('birth_name', 'B', fuzzy: true)->field('mother_name', 'C', fuzzy: true)
            ->field('birth_place', 'C', fuzzy: true)->field('notes', 'D')
            ->filter('birth_date', 'date')->filter('tax_id', 'string')->filter('created_at', 'date')
            ->build();
    }

    public function testProposesComparatorsByFieldNameAndType(): void
    {
        $candidates = (new LinkageSuggester())->candidates($this->people());

        self::assertSame(
            ['name:person_name:birth_name', 'mother_name:person_name:', 'birth_date:date:', 'birth_place:place:'],
            array_map(static fn(LinkageCandidate $c): string => sprintf('%s:%s:%s', $c->field, $c->comparator, $c->alsoAgainst ?? ''), $candidates),
        );
    }

    public function testAnIdentifierFilterIsOfferedWhenItIsAFuzzyFieldToo(): void
    {
        $index = IndexDefinition::builder('people')->fromTable('p')->field('name', 'A', fuzzy: true)->field('tax_id', 'B', fuzzy: true)->build();

        $candidates = (new LinkageSuggester())->candidates($index);

        self::assertSame(['tax_id:identifier', 'name:person_name'], array_map(static fn(LinkageCandidate $c): string => $c->field . ':' . $c->comparator, $candidates));
    }

    public function testFieldsThatCannotBeComparedAreLeftOutWithANote(): void
    {
        $index = IndexDefinition::builder('people')->fromTable('p')
            ->field('name', 'A')->field('company', 'B', fuzzy: true, granted: 'ROLE_X')->field('city', 'C', fuzzy: true, many: ['from' => 'c', 'key' => 'p_id', 'column' => 'v'])
            ->build();
        $notes = [];

        $candidates = (new LinkageSuggester())->candidates($index, $notes);

        self::assertSame([], $candidates);
        self::assertCount(3, $notes);
        self::assertStringContainsString('not fuzzy', $notes[0]);
        self::assertStringContainsString('restricted', $notes[1]);
        self::assertStringContainsString('many field', $notes[2]);
    }

    public function testNothingToProposeForAnIndexWithoutLinkageFields(): void
    {
        $index = IndexDefinition::builder('docs')->fromTable('d')->field('title', 'A', fuzzy: true)->field('body', 'D')->build();

        self::assertSame([], (new LinkageSuggester())->candidates($index));
    }

    public function testThePrintedProfileLoadsAndReadsBack(): void
    {
        $suggester = new LinkageSuggester();
        $index = $this->people();

        $suggestion = $suggester->suggest($index, $suggester->candidates($index), ['hu', 'en']);

        self::assertSame([], $suggestion->problems);
        self::assertNotNull($suggestion->yaml);
        $profile = self::profile($suggestion->yaml);
        self::assertSame('people', $profile['index']);
        self::assertSame(['hu', 'en'], $profile['locales']);
        self::assertSame(['comparator' => 'person_name', 'also_against' => 'birth_name'], $profile['compare']['name']);
        self::assertSame('date', $profile['compare']['birth_date']);
        self::assertSame(['name'], $profile['block']);
        self::assertArrayNotHasKey('rules', $profile);
    }

    public function testRulesPepperAndRetentionAreOnlyComments(): void
    {
        $suggester = new LinkageSuggester();
        $index = $this->people();

        $yaml = (string) $suggester->suggest($index, $suggester->candidates($index))->yaml;

        self::assertStringContainsString("# rules:\n        #   same_name_other_birth_date: { all: { name: agree, birth_date: disagree }, cap: review }", $yaml);
        self::assertStringContainsString('# Personal data: set fuzzphony.linkage.pepper', $yaml);
        self::assertStringContainsString('docs/linkage-privacy.md', $yaml);
        // every line after the profile body is a comment: dropping them leaves the same data
        $withoutComments = implode("\n", array_filter(explode("\n", $yaml), static fn(string $l): bool => !str_starts_with(trim($l), '#')));
        self::assertSame(Yaml::parse($withoutComments), Yaml::parse($yaml));
    }

    public function testTheCommentedRuleLoadsWhenUncommented(): void
    {
        $suggester = new LinkageSuggester();
        $index = $this->people();
        $yaml = (string) $suggester->suggest($index, $suggester->candidates($index))->yaml;

        $uncommented = preg_replace('/^(\s+)# (rules:|  same_name_other_birth_date:)/m', '$1$2', $yaml);

        $rules = self::profile((string) $uncommented)['rules'] ?? [];
        self::assertSame(['all' => ['name' => 'agree', 'birth_date' => 'disagree'], 'cap' => 'review'], $rules['same_name_other_birth_date']);
    }

    public function testNoRuleAndNoPersonalHintForACompanyOnlyProfile(): void
    {
        $index = IndexDefinition::builder('firms')->fromTable('f')->field('company_name', 'A', fuzzy: true)->build();
        $suggester = new LinkageSuggester();

        $yaml = (string) $suggester->suggest($index, $suggester->candidates($index))->yaml;

        self::assertStringContainsString('company_name: company_name', $yaml);
        self::assertStringNotContainsString('rules', $yaml);
        self::assertStringNotContainsString('Personal data', $yaml);
    }

    public function testAnIdentifierGetsTheGenericSchemeAndABlockWhenItIsTheOnlyKey(): void
    {
        $index = IndexDefinition::builder('ids')->fromTable('i')->field('tax_id', 'A', fuzzy: true)->filter('birth_date', 'date')->build();
        $suggester = new LinkageSuggester();

        $yaml = (string) $suggester->suggest($index, $suggester->candidates($index))->yaml;

        self::assertStringContainsString('tax_id: { comparator: identifier, scheme: generic }', $yaml);
        self::assertStringContainsString('block: [tax_id]', $yaml);
        self::assertStringContainsString('generic scheme', $yaml);
    }

    public function testNothingChosenOrOnlyADateIsAClearProblemNotAnException(): void
    {
        $index = $this->people();
        $suggester = new LinkageSuggester();

        $none = $suggester->suggest($index, []);
        $dateOnly = $suggester->suggest($index, [new LinkageCandidate('birth_date', 'date')]);

        self::assertNull($none->yaml);
        self::assertStringContainsString('at least one compared field', $none->problems[0]);
        self::assertNull($dateOnly->yaml);
        self::assertStringContainsString('not only a date', $dateOnly->problems[0]);
    }

    public function testAProfileTheValidatorRefusesIsNeverPrinted(): void
    {
        $index = $this->people();

        $suggestion = (new LinkageSuggester())->suggest($index, [new LinkageCandidate('name', 'person_name'), new LinkageCandidate('tax_id', 'identifier', 'no.such_scheme')]);

        self::assertNull($suggestion->yaml);
        self::assertStringContainsString('no.such_scheme', implode(' ', $suggestion->problems));
    }

    public function testAFieldTheIndexDoesNotHaveIsRefused(): void
    {
        $suggestion = (new LinkageSuggester())->suggest($this->people(), [new LinkageCandidate('nope', 'person_name')]);

        self::assertNull($suggestion->yaml);
        self::assertNotSame([], $suggestion->problems);
    }

    public function testScalarsAreQuotedOnlyWhenNeeded(): void
    {
        self::assertSame('birth_date', LinkageSuggester::scalar('birth_date'));
        self::assertSame("'my-field'", LinkageSuggester::scalar('my-field'));
        self::assertSame("'it''s'", LinkageSuggester::scalar("it's"));
    }

    public function testAnIndexNameThatIsNotAValidProfileNameGetsOne(): void
    {
        $index = IndexDefinition::builder('_2024_')->fromTable('p')->field('name', 'A', fuzzy: true)->build();
        $suggester = new LinkageSuggester();

        $suggestion = $suggester->suggest($index, $suggester->candidates($index));

        self::assertSame([], $suggestion->problems);
        self::assertStringContainsString("      p_2024:
        index: _2024_
", (string) $suggestion->yaml);
    }
}
