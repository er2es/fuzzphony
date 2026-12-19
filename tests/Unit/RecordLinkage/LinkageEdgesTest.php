<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\RecordLinkage\Compare\PersonNameComparator;
use Fuzzphony\RecordLinkage\Dedupe\DedupeOptions;
use Fuzzphony\RecordLinkage\Dedupe\DedupeProfiles;
use Fuzzphony\RecordLinkage\Dedupe\DedupeRun;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Privacy\LinkagePrivacy;
use Fuzzphony\RecordLinkage\Weights\InMemoryWeights;
use Fuzzphony\Tests\Unit\UnusedEngine;
use PHPUnit\Framework\TestCase;

/** The refusals and the empty answers of the record-linkage layer that need no database. */
final class LinkageEdgesTest extends TestCase
{
    public function testTheDedupeOptionsRefuseABatchOfZeroAndANegativeWorkerTimeout(): void
    {
        foreach ([
            ['batch' => 0, 'dedupe: the batch size must be at least 1.'],
            ['workerTimeout' => -1, 'dedupe: the worker timeout must be 0 (no limit) or a number of seconds.'],
        ] as $case) {
            $message = array_pop($case);
            try {
                new DedupeOptions(...$case);
                self::fail('expected a refusal: ' . $message);
            } catch (InvalidQuery $e) {
                self::assertSame($message, $e->getMessage());
            }
        }
        self::assertSame(1, new DedupeOptions(batch: 1)->batch);
        self::assertSame(0, new DedupeOptions(workerTimeout: 0)->workerTimeout);
    }

    public function testTheProfilesWithDedupeListThemselvesByNameOrWithTheirIndex(): void
    {
        $indexes = new IndexRegistry([IndexDefinition::builder('people')->fromTable('person')->field('name', 'A', fuzzy: true)->build()]);
        $profiles = new ProfileRegistry($indexes);
        $base = ['index' => 'people', 'locales' => ['en'], 'compare' => ['name' => 'person_name'], 'block' => ['name'], 'thresholds' => ['match' => 0.95, 'review' => 0.5]];
        $profiles->register(ProfileLoader::fromArray('plain', $base), 'test');
        $profiles->register(ProfileLoader::fromArray('batch', ['dedupe' => true] + $base), 'test');
        $profiles->register(ProfileLoader::fromArray('inc', ['dedupe' => ['incremental' => true]] + $base), 'test');
        $profiles->register(ProfileLoader::fromArray('gold', ['dedupe' => ['golden' => true]] + $base), 'test');

        self::assertSame(['batch', 'inc', 'gold'], iterator_to_array(new DedupeProfiles($profiles), false));
        self::assertSame(['inc'], iterator_to_array(new DedupeProfiles($profiles, incremental: true), false));
        self::assertSame(['gold' => 'people'], iterator_to_array(new DedupeProfiles($profiles, golden: true)));
    }

    public function testAPersonNameWithNothingInItHasNoTerms(): void
    {
        self::assertSame([], new PersonNameComparator(PackLoader::load(['en']))->terms('   '));
    }

    public function testLinkageNeedsThePostgresEngine(): void
    {
        $fuzzphony = new Fuzzphony(new class extends UnusedEngine {}, new IndexRegistry([IndexDefinition::builder('people')->fromTable('person')->field('name', 'A')->build()]));
        $connection = self::createStub(Connection::class);
        $profiles = new ProfileRegistry($fuzzphony->registry());

        foreach ([
            static fn() => new DedupeRun($fuzzphony, $connection, $profiles, new InMemoryWeights()),
            static fn() => new LinkagePrivacy($fuzzphony, $connection, $profiles),
        ] as $build) {
            try {
                $build();
                self::fail('expected a refusal');
            } catch (InvalidConfiguration $e) {
                self::assertStringStartsWith('Record linkage needs the PostgreSQL engine, got ', $e->getMessage());
            }
        }
    }
}
