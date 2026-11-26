<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle;

use Fuzzphony\Bundle\FuzzphonyBundle;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\RecordLinkage\Attribute\AsLinkProfile;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistryFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/** The opt-in of record linkage: without `fuzzphony.linkage` the container has nothing of it; with it, exactly the profile registry. */
final class FuzzphonyBundleLinkageTest extends TestCase
{
    use BuildsBundleContainer;

    private const array PROFILE = [
        'index' => 'people',
        'locales' => ['hu', 'en'],
        'compare' => ['name' => ['comparator' => 'person_name'], 'born' => ['comparator' => 'date']],
        'block' => ['born'],
    ];

    /** @return array<string, string> */
    private function everything(ContainerBuilder $c): array
    {
        $all = [];
        foreach ($c->getDefinitions() as $id => $definition) {
            $all['service:' . $id] = $definition->getClass() ?? '';
            foreach (array_keys($definition->getTags()) as $tag) {
                $all['tag:' . $id . ':' . $tag] = $tag;
            }
        }
        foreach ($c->getAliases() as $id => $alias) {
            $all['alias:' . $id] = (string) $alias;
        }
        foreach ($c->getParameterBag()->all() as $name => $value) {
            $all['parameter:' . $name] = json_encode($value, \JSON_THROW_ON_ERROR);
        }

        return $all;
    }

    public function testWithoutTheKeyNothingOfLinkageExistsInTheContainer(): void
    {
        $container = $this->buildContainer();
        $everything = $this->everything($container);

        foreach ($everything as $key => $value) {
            self::assertDoesNotMatchRegularExpression('/linkage|link_profile|RecordLinkage/i', $key . ' ' . $value);
        }
        self::assertSame($everything, $this->everything($this->buildContainer(['indexes' => []])), 'an empty section changes nothing');
    }

    public function testTheKeyAddsExactlyTheProfileRegistry(): void
    {
        $without = $this->everything($this->buildContainer());
        $with = $this->everything($this->buildContainer(['linkage' => null]));

        $added = array_keys(array_diff_key($with, $without));
        sort($added);
        self::assertSame(['alias:' . ProfileRegistry::class, 'service:fuzzphony.linkage.profiles'], $added);
        self::assertSame([], array_diff_key($without, $with), 'and removes nothing');
        self::assertSame([], array_diff_assoc(array_intersect_key($with, $without), $without), 'and changes nothing else');
    }

    public function testTheRegistryServiceTakesTheYamlProfilesAndTheTaggedClasses(): void
    {
        $container = $this->buildContainer(['linkage' => ['locale_paths' => ['%kernel.project_dir%/x'], 'profiles' => ['person' => self::PROFILE]]]);
        $definition = $container->getDefinition('fuzzphony.linkage.profiles');

        self::assertSame([ProfileRegistryFactory::class, 'create'], $definition->getFactory());
        self::assertSame(['person' => self::PROFILE], $definition->getArgument(1));
        self::assertSame(['%kernel.project_dir%/x'], $definition->getArgument(2));
        self::assertTrue($container->getAlias(ProfileRegistry::class)->isPublic());
    }

    public function testAProfileClassServiceIsTagged(): void
    {
        $container = $this->kernelContainer();
        $bundle = new FuzzphonyBundle();
        $bundle->build($container);
        $reflection = new \ReflectionClass(LinkageTestProfile::class);
        $callbacks = $container->getAttributeAutoconfigurators();
        self::assertArrayHasKey(AsLinkProfile::class, $callbacks);
        $child = new ChildDefinition('');
        $callbacks[AsLinkProfile::class][0]($child, $reflection->getAttributes(AsLinkProfile::class)[0]->newInstance(), $reflection);

        self::assertArrayHasKey(FuzzphonyBundle::LINK_PROFILE_TAG, $child->getTags());
    }

    public function testAStructurallyBrokenYamlProfileFailsTheContainerBuild(): void
    {
        $this->expectException(InvalidDefinition::class);
        $this->expectExceptionMessage('unknown comparator "persn_name" (did you mean "person_name"?)');

        $this->buildContainer(['linkage' => ['profiles' => ['person' => ['index' => 'people', 'locales' => ['hu'], 'compare' => ['name' => 'persn_name'], 'block' => ['name']]]]]);
    }

    public function testAProfileThatIsNotAMapFailsTheContainerBuild(): void
    {
        $this->expectException(InvalidDefinition::class);

        $this->buildContainer(['linkage' => ['profiles' => ['person' => 'people']]]);
    }

    public function testAnUnknownLinkageKeyIsRejectedByTheTree(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->buildContainer(['linkage' => ['profile' => []]]);
    }

    public function testTheBuiltRegistryValidatesAgainstTheIndexRegistry(): void
    {
        $indexes = new IndexRegistry();
        $indexes->register(IndexDefinition::builder('people')->fromTable('p')->field('name', 'A', fuzzy: true)->filter('born', 'date')->build());

        $registry = ProfileRegistryFactory::create($indexes, ['person' => self::PROFILE], [], [new LinkageTestProfile()]);

        self::assertSame(['tp', 'person'], array_keys($registry->all()));
    }
}

#[AsLinkProfile('tp', index: 'people')]
final class LinkageTestProfile
{
    public function build(\Fuzzphony\RecordLinkage\Definition\LinkProfile $p): void
    {
        $p->locales('hu')->compare('name', \Fuzzphony\RecordLinkage\Definition\Comparator::personName())->block('name');
    }
}
