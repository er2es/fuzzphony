<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\Command;

use Fuzzphony\Bundle\Command\VocabularyPruneCommand;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Tests\Conformance\EngineConformanceTestCase;
use Fuzzphony\Tests\Fixtures\Indexes;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class VocabularyPruneCommandTest extends TestCase
{
    public function testItRemovesTheWordsOfDeletedDocumentsAndPrintsOnlyCounts(): void
    {
        $c = PostgresTestCase::connect();
        PostgresTestCase::createFixtures($c, EngineConformanceTestCase::fixtureRows());
        $c->execute("INSERT INTO fz_product VALUES (6, 'Zsigmondovics Aladar', 'x', 1, 100, true, 1, now())");
        $fz = new Fuzzphony(new PostgresEngine($c), new IndexRegistry([Indexes::products('manual')]));
        $fz->schema()->apply($c);
        $fz->reindex('products');
        $c->execute('DELETE FROM fz_product WHERE id = 6');
        $fz->refresh('products', [6]);
        $tester = new CommandTester(new VocabularyPruneCommand($fz));

        $tester->execute(['--word' => ['zsigmondovics'], '--format' => 'json']);
        self::assertSame('{"removed":{"products":1}}', trim($tester->getDisplay()));
        $tester->execute(['--word' => ['zsigmondovics'], '--json' => true]);
        self::assertStringContainsString('{"removed":{"products":0}}', $tester->getDisplay());
        self::assertStringContainsString('--json option is deprecated, use --format=json', $tester->getDisplay());
        self::assertNotContains('zsigmondovics', array_column($c->fetchAll('SELECT word FROM fuzzphony_products__vocab'), 'word'));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('products: 1 words removed', $tester->getDisplay());
        self::assertStringNotContainsString('zsigmond', $tester->getDisplay());
        $tester->execute(['index' => 'products']);
        self::assertStringContainsString('products: 0 words removed', $tester->getDisplay());
    }

    public function testNoIndexesAnIndexWithoutFuzzyFieldsAndAMissingVocabulary(): void
    {
        $c = PostgresTestCase::connect();
        $none = new CommandTester(new VocabularyPruneCommand(new Fuzzphony(new PostgresEngine($c), new IndexRegistry([]))));
        self::assertSame(Command::SUCCESS, $none->execute([]));
        self::assertStringContainsString('No search index is configured', $none->getDisplay());

        $plain = \Fuzzphony\Core\Definition\IndexDefinition::builder('plain')->fromTable('fz_plain')->field('title', 'A')->sync('manual')->build();
        $skipped = new CommandTester(new VocabularyPruneCommand(new Fuzzphony(new PostgresEngine($c), new IndexRegistry([$plain]))));
        self::assertSame(Command::SUCCESS, $skipped->execute(['--format' => 'json']));
        self::assertSame('{"removed":[]}', trim($skipped->getDisplay()), 'an index without a fuzzy field has no vocabulary');

        PostgresTestCase::createFixtures($c, EngineConformanceTestCase::fixtureRows());
        $broken = new CommandTester(new VocabularyPruneCommand(new Fuzzphony(new PostgresEngine($c), new IndexRegistry([Indexes::products('manual')]))));
        self::assertSame(Command::FAILURE, $broken->execute([]));
        self::assertStringContainsString('products: ', $broken->getDisplay());
    }
}
