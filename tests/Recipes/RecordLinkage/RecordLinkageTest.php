<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Recipes\RecordLinkage;

use Fuzzphony\Core\Definition\ArrayDefinitionLoader;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Search\Actor;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Scoring\Verdict;
use Fuzzphony\RecordLinkage\Training\Trainer;
use Fuzzphony\RecordLinkage\Training\TrainOptions;
use Fuzzphony\RecordLinkage\Weights\InMemoryWeights;
use Fuzzphony\RecordLinkage\Weights\Weights;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Everything docs/recipes/record-linkage.md claims: the index and the profile of the recipe (config/*.yaml) go through the real definition
 * loader and the real profile validator, the weights are trained on a small ERP table and the lookup of the recipe finds the duplicate.
 */
final class RecordLinkageTest extends TestCase
{
    private const string TABLES = 'erp_customer, erp_address, fuzzphony_erp_dupes, fuzzphony_erp_dupes__vocab, fuzzphony_erp_dupes__next, fuzzphony_erp_dupes__changes';

    private const array NAMES = ['Duna', 'Tisza', 'Balaton', 'Mecsek', 'Matra', 'Bakony', 'Pannon', 'Alfold', 'Magyar', 'Budai', 'Pesti', 'Hajdu', 'Zemplen', 'Karpat', 'Nova', 'Delta', 'Omega', 'Primusz', 'Szivarvany', 'Gyongyos'];
    private const array KINDS = ['Kereskedelmi', 'Szolgaltato', 'Epito', 'Gepgyarto', 'Logisztikai', 'Elelmiszer'];
    private const array CITIES = ['Szeged', 'Debrecen', 'Pecs', 'Gyor', 'Miskolc', 'Budapest'];

    private Linker $linker;

    #[\Override]
    protected function setUp(): void
    {
        $connection = PostgresTestCase::connect();
        $connection->execute('DROP TABLE IF EXISTS ' . self::TABLES . ' CASCADE');
        $connection->execute('CREATE TABLE erp_customer (id bigint PRIMARY KEY, kind text NOT NULL, name text NOT NULL, tax_no text, email text NOT NULL)');
        $connection->execute('CREATE TABLE erp_address (id bigint PRIMARY KEY, customer_id bigint NOT NULL, kind text NOT NULL, city text NOT NULL)');
        $rows = [
            // the customer of the recipe, once more with a shorter name and the same tax number, and a person who is never a candidate
            [1, 'company', 'Alfa Kereskedelmi Kft.', '12345676-2-06', 'info@alfa.example', 'Szeged'],
            [2, 'company', 'Alfa Kft.', '12345676-2-06', 'info@alfa.example', 'Szeged'],
            [3, 'person', 'Alfa Kereskedelmi Kovacs', '', 'kovacs@example.org', 'Szeged'],
        ];
        for ($id = 10; $id < 330; ++$id) {
            $n = $id - 10;
            $name = self::NAMES[$n % 20] . ' ' . self::KINDS[intdiv($n, 20) % 6];
            $rows[] = [$id, 'company', $name . ($n % 3 === 0 ? ' Kft.' : ' Zrt.'), self::taxNumber($n), 'office' . $id . '@firm.example', self::CITIES[$n % 6]];
            if ($n % 5 === 0) {
                // a duplicate of every fifth company: the name with a typo, the same tax number, email and city
                $rows[] = [$id + 1000, 'company', $name . ' Kf.', self::taxNumber($n), 'office' . $id . '@firm.example', self::CITIES[$n % 6]];
            }
        }
        foreach ($rows as [$id, $kind, $name, $tax, $email, $city]) {
            $connection->execute('INSERT INTO erp_customer VALUES (:id, :kind, :name, :tax, :email)', ['id' => $id, 'kind' => $kind, 'name' => $name, 'tax' => $tax, 'email' => $email]);
            $connection->execute('INSERT INTO erp_address VALUES (:id, :id, :kind, :city)', ['id' => $id, 'kind' => 'billing', 'city' => $city]);
        }

        $index = (new ArrayDefinitionLoader())->load('erp_dupes', self::section('indexes.yaml', 'indexes', 'erp_dupes'));
        $fuzzphony = Fuzzphony::postgres($connection, [$index]);
        $fuzzphony->schema()->apply($connection);
        $fuzzphony->reindex('erp_dupes');

        $profile = ProfileLoader::fromArray('erp_company', self::section('linkage.yaml', 'linkage', 'profiles', 'erp_company'));
        $registry = new ProfileRegistry($fuzzphony->registry());
        $registry->register($profile, 'recipe');
        $trained = (new Trainer($fuzzphony, $connection, $registry))->train('erp_company', null, new TrainOptions(sample: 300, randomPairs: 3000, minRows: 100));
        $weights = (new InMemoryWeights())->set('erp_company', null, new Weights(1, $trained->model));
        $this->linker = Linker::postgres($fuzzphony, [$profile], $weights, connection: $connection);
    }

    #[\Override]
    protected function tearDown(): void
    {
        PostgresTestCase::connect()->execute('DROP TABLE IF EXISTS ' . self::TABLES . ' CASCADE');
    }

    /** @return array<string, mixed> the entry of a recipe file under fuzzphony: and the given keys */
    private static function section(string $file, string ...$path): array
    {
        $data = Yaml::parseFile(__DIR__ . '/config/' . $file);
        self::assertIsArray($data);
        $data = $data['fuzzphony'] ?? null;
        foreach ($path as $key) {
            self::assertIsArray($data);
            $data = $data[$key] ?? null;
        }
        self::assertIsArray($data);

        return array_combine(array_map(strval(...), array_keys($data)), $data);
    }

    /** A valid Hungarian tax number as the recipe's index holds it: 7 digits, the check digit, the VAT code 2 and a county code. */
    private static function taxNumber(int $n): string
    {
        $digits = sprintf('%07d', 1000000 + $n * 7919);
        $sum = 0;
        foreach (str_split($digits) as $i => $d) {
            $sum += (int) $d * [9, 7, 3, 1, 9, 7, 3][$i];
        }

        return $digits . ((10 - $sum % 10) % 10) . '-2-06';
    }

    public function testTheIndexAndTheProfileOfTheRecipeAreValid(): void
    {
        $profile = ProfileLoader::fromArray('erp_company', self::section('linkage.yaml', 'linkage', 'profiles', 'erp_company'));

        self::assertSame('erp_dupes', $profile->index);
        self::assertSame(['name', 'tax_no', 'email', 'city'], array_keys($profile->compare));
        self::assertCount(2, $profile->rules);
    }

    public function testALookupFindsTheDuplicateAndNotThePerson(): void
    {
        $linker = $this->linker;
        $actor = Actor::anonymous();

        ob_start();
        // region: lookup
        $result = $linker->profile('erp_company')->asActor($actor)->limit(5)->match([
            'name' => 'Alfa Kereskedelmi Kft.',
            'tax_no' => '12345676-2-06',
            'city' => 'Szeged',
        ]);

        foreach ($result->candidates as $candidate) {
            // verdict: match, review or non-match; similarity in percent; the evidence per field
            printf("%s %s %.0f%%\n", $candidate->id, $candidate->verdict->value, $candidate->similarity);
        }
        // endregion
        $printed = (string) ob_get_clean();

        $ids = array_map(static fn($c): int|string => $c->id, $result->candidates);
        self::assertContains(1, $ids, (string) json_encode($result->toArray()));
        self::assertContains(2, $ids);
        self::assertNotContains(3, $ids, 'the recipe works on customers of kind company');
        self::assertStringContainsString('1 ', $printed);
        self::assertContains($result->candidates[0]->verdict, [Verdict::Match, Verdict::Review]);
    }
}
