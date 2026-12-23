<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\Bridge;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Fuzzphony\Bridge\Doctrine\EntitySource;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IdType;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Family;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Item;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Review;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Tag;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** The source query and the watches made of property paths: every change of a related row reaches the documents it is part of. */
final class EntitySourceTest extends TestCase
{
    private const string TAG = '11111111-1111-4111-8111-111111111111';
    private const string OTHER_TAG = '22222222-2222-4222-8222-222222222222';

    private Connection $connection;
    private EntityManagerInterface $em;
    private Fuzzphony $fuzzphony;

    /** Every change is followed in both trigger-driven modes: two watches of one table must not replace each other. */
    private function index(string $sync): void
    {
        $this->em = new EntityManager(DoctrineTestCase::dbalConnection(), DoctrineTestCase::attributeConfig([__DIR__ . '/../../Fixtures/EasyAdmin/Entity']));
        new SchemaTool($this->em)->createSchema($this->em->getMetadataFactory()->getAllMetadata());

        $source = new EntitySource($this->em, Item::class);
        foreach (['name' => 'productName', 'family' => 'family.name', 'parent' => 'family.parent.name', 'tags' => 'tags.label', 'reviews' => 'reviews.comment'] as $column => $path) {
            $source->add($column, $path);
        }
        $builder = $source->applyTo(IndexDefinition::builder('ea_items'))->sync($sync)->language('simple');
        foreach (['name', 'family', 'parent', 'tags', 'reviews'] as $field) {
            $builder->field($field);
        }
        $this->fuzzphony = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([$builder->build()]));
        $this->fuzzphony->schema()->apply($this->connection);

        $parent = new Family('Garden');
        $family = new Family('Plants', $parent);
        $item = new Item('Monstera', 'P-1', family: $family);
        $item->tags->add($tag = new Tag(self::TAG, 'Tropical'));
        $item->reviews->add(new Review($item, 'Arrived healthy'));
        $bare = new Item('Shovel', 'S-1');
        foreach ([$parent, $family, $tag, new Tag(self::OTHER_TAG, 'Shade'), $item, $bare] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->catchUp();
    }

    private function catchUp(): void
    {
        $this->fuzzphony->engine()->processQueue($this->fuzzphony->definition('ea_items'), 100);
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        self::dropTables($this->connection);
    }

    #[\Override]
    protected function tearDown(): void
    {
        self::dropTables($this->connection);
    }

    public static function dropTables(Connection $connection): void
    {
        // every table of tests/Fixtures/EasyAdmin, whatever is added there
        foreach ($connection->fetchAll("SELECT CAST(c.oid::regclass AS text) AS name FROM pg_class AS c WHERE c.relnamespace = 'public'::regnamespace AND c.relkind = 'r' AND (starts_with(c.relname, 'ea_') OR c.relname IN ('order', 'fuzzphony_ea_items'))") as ['name' => $name]) {
            $connection->execute(sprintf('DROP TABLE %s CASCADE', Coerce::str($name)));
        }
    }

    #[TestWith(['trigger'])]
    #[TestWith(['queue'])]
    public function testEveryPathIsSearchable(string $sync): void
    {
        $this->index($sync);
        foreach (['monstera', 'plants', 'garden', 'tropical', 'healthy'] as $word) {
            self::assertSame([1], $this->found($word), $word);
        }
        self::assertSame([2], $this->found('shovel'), 'a row without related rows is a document too');
    }

    /** @return iterable<string, array{string, string, list<int>}> */
    public static function changes(): iterable
    {
        yield 'the row itself' => ["UPDATE ea_item SET productname = 'Orchid' WHERE id = 1", 'orchid', [1]];
        yield 'a to-one target is renamed' => ["UPDATE ea_family SET name = 'Greenery' WHERE name = 'Plants'", 'greenery', [1]];
        yield 'a to-one target of a to-one target is renamed' => ["UPDATE ea_family SET name = 'Outdoor' WHERE name = 'Garden'", 'outdoor', [1]];
        yield 'the row points at another target' => ['UPDATE ea_item SET family_id = (SELECT id FROM ea_family WHERE name = \'Garden\') WHERE id = 2', 'garden', [1, 2]];
        yield 'a child row is added' => ["INSERT INTO ea_review (item_id, comment) VALUES (2, 'Sturdy handle')", 'sturdy', [2]];
        yield 'a child row is changed' => ["UPDATE ea_review SET comment = 'Broken pot'", 'broken', [1]];
        yield 'a child row is deleted' => ['DELETE FROM ea_review', 'healthy', []];
        yield 'a child row moves to another parent' => ['UPDATE ea_review SET item_id = 2', 'healthy', [2]];
        yield 'a many-to-many link is added' => [sprintf("INSERT INTO ea_item_tag (item_id, tag_id) VALUES (2, '%s')", self::OTHER_TAG), 'shade', [2]];
        yield 'a many-to-many link is removed' => ['DELETE FROM ea_item_tag', 'tropical', []];
        yield 'a many-to-many target is renamed' => [sprintf('UPDATE "order" SET "labelText" = \'Rainforest\' WHERE id = \'%s\'', self::TAG), 'rainforest', [1]];
    }

    /** @param list<int> $expected */
    #[DataProvider('changes')]
    public function testAChangeOfARelatedRowIsFollowed(string $sql, string $word, array $expected): void
    {
        foreach (['trigger', 'queue'] as $sync) {
            $this->index($sync);
            $this->connection->execute($sql);
            $this->catchUp();

            self::assertSame($expected, $this->found($word), $sync);
            $this->setUp();
        }
    }

    /** @return iterable<string, array{string}> */
    public static function unsupported(): iterable
    {
        yield 'no such property' => ['nothing'];
        yield 'no such property of the target' => ['family.nothing'];
        yield 'an association without its property' => ['family'];
        yield 'a field cannot be followed' => ['productName.length'];
    }

    #[DataProvider('unsupported')]
    public function testAPathThatIsNoPropertyIsRefused(string $path): void
    {
        $this->index('manual');
        $this->expectException(InvalidDefinition::class);
        $this->expectExceptionMessage($path);
        new EntitySource($this->em, Item::class)->add('field', $path);
    }

    /** @return iterable<string, array{string, IdType}> */
    public static function idTypes(): iterable
    {
        yield 'integer' => ['integer', IdType::Int];
        yield 'uuid' => ['guid', IdType::Uuid];
        yield 'text' => ['string', IdType::String];
        yield 'an own type on a uuid column' => ['ea_test_uuid', IdType::Uuid];
        yield 'an own type on an integer column' => ['ea_test_int', IdType::Int];
    }

    #[DataProvider('idTypes')]
    public function testTheIdHasTheTypeOfItsColumn(string $type, IdType $expected): void
    {
        self::assertSame($expected, $this->withId($type)->applyTo(IndexDefinition::builder('ea_ids'))->field('name')->build()->idType);
    }

    public function testAnIdThatCannotBeComparedIsRefused(): void
    {
        $this->expectException(InvalidDefinition::class);
        $this->expectExceptionMessage('NUMERIC');
        $this->withId('decimal')->applyTo(IndexDefinition::builder('ea_ids'));
    }

    private function withId(string $type): EntitySource
    {
        foreach (['ea_test_uuid' => new class extends Type {
            #[\Override]
            public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
            {
                return $platform->getGuidTypeDeclarationSQL($column);
            }
        }, 'ea_test_int' => new class extends IntegerType {}] as $name => $own) {
            if (!Type::hasType($name)) {
                Type::getTypeRegistry()->register($name, $own);
            }
        }
        $em = new EntityManager(DoctrineTestCase::dbalConnection(), DoctrineTestCase::attributeConfig([__DIR__ . '/../../Fixtures/EasyAdmin/Entity']));
        $em->getClassMetadata(Item::class)->getFieldMapping('id')->type = $type;
        $source = new EntitySource($em, Item::class);
        $source->add('name', 'productName');

        return $source;
    }

    /** @return list<int> */
    private function found(string $word): array
    {
        $ids = array_map(intval(...), $this->fuzzphony->in('ea_items')->query($word)->asSystem()->get()->ids());
        sort($ids);

        return $ids;
    }
}
