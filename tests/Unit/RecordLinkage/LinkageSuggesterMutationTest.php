<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\RecordLinkage\Wizard\LinkageCandidate;
use Fuzzphony\RecordLinkage\Wizard\LinkageSuggester;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The wizard's linkage step: the fields it skips over, the hints it prints and the profile names it makes. */
final class LinkageSuggesterMutationTest extends TestCase
{
    public function testAFieldAndAFilterThatAreNoLinkageFieldsDoNotStopTheScan(): void
    {
        $index = IndexDefinition::builder('p')->fromTable('p')
            ->field('title', 'A')->field('name', 'A', fuzzy: true)
            ->filter('price', 'int')->filter('birth_date', 'date')
            ->build();

        self::assertSame(
            ['name:person_name', 'birth_date:date'],
            array_map(static fn(LinkageCandidate $c): string => $c->field . ':' . $c->comparator, new LinkageSuggester()->candidates($index)),
        );
    }

    public function testTheIdentifierHintIsPrintedOnlyWithAnIdentifier(): void
    {
        $with = IndexDefinition::builder('p')->fromTable('p')->field('name', 'A', fuzzy: true)->field('tax_id', 'A', fuzzy: true)->build();
        $without = IndexDefinition::builder('p')->fromTable('p')->field('name', 'A', fuzzy: true)->field('birth_place', 'A', fuzzy: true)->build();
        $suggester = new LinkageSuggester();

        self::assertStringContainsString('# Identifiers use the generic scheme;', (string) $suggester->suggest($with, $suggester->candidates($with))->yaml);
        self::assertStringNotContainsString('Identifiers use the generic scheme', (string) $suggester->suggest($without, $suggester->candidates($without))->yaml);
    }

    /** @return iterable<string, array{string, string}> */
    public static function profileNames(): iterable
    {
        yield 'a leading underscore goes, a name that then starts with a digit gets a prefix' => ['_1abc', 'p_1abc'];
        yield 'cut at 41 characters' => [str_repeat('a', 40) . 'bc', str_repeat('a', 40) . 'b'];
        yield 'a cut that ends in an underscore loses it' => [str_repeat('a', 40) . '_bbbb', str_repeat('a', 40)];
        yield 'a short name stays' => ['people_index', 'people_index'];
    }

    #[DataProvider('profileNames')]
    public function testTheProfileNameComesFromTheIndexName(string $indexName, string $profile): void
    {
        $index = IndexDefinition::builder($indexName)->fromTable('p')->field('name', 'A', fuzzy: true)->build();
        $suggester = new LinkageSuggester();

        $yaml = (string) $suggester->suggest($index, $suggester->candidates($index))->yaml;

        self::assertStringContainsString("\n      $profile:\n        index: $indexName\n", $yaml);
    }
}
