<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle;

use Fuzzphony\Bundle\Command\DoctorCommand;
use Fuzzphony\Bundle\Command\LinkageAdviseCommand;
use Fuzzphony\Bundle\Command\LinkageAuditCommand;
use Fuzzphony\Bundle\Command\LinkageDecideCommand;
use Fuzzphony\Bundle\Command\LinkageDecideWhereCommand;
use Fuzzphony\Bundle\Command\LinkageDedupeCommand;
use Fuzzphony\Bundle\Command\LinkageErasedCommand;
use Fuzzphony\Bundle\Command\LinkageEvaluateCommand;
use Fuzzphony\Bundle\Command\LinkageForgetCommand;
use Fuzzphony\Bundle\Command\LinkageGoldenCommand;
use Fuzzphony\Bundle\Command\LinkageGoldenExportCommand;
use Fuzzphony\Bundle\Command\LinkageIncrementalCommand;
use Fuzzphony\Bundle\Command\LinkageMatchCommand;
use Fuzzphony\Bundle\Command\LinkageNextLabelsCommand;
use Fuzzphony\Bundle\Command\LinkagePlacesCheckCommand;
use Fuzzphony\Bundle\Command\LinkagePlacesCompareCommand;
use Fuzzphony\Bundle\Command\LinkagePurgeCommand;
use Fuzzphony\Bundle\Command\LinkageRefitCommand;
use Fuzzphony\Bundle\Command\LinkageReviewCommand;
use Fuzzphony\Bundle\Command\LinkageSubjectCommand;
use Fuzzphony\Bundle\Command\LinkageTrainCommand;
use Fuzzphony\Bundle\Command\LinkageWeightsCommand;
use Fuzzphony\Bundle\Command\LinkageWhyCommand;
use Fuzzphony\Bundle\Command\SchemaCommand;
use Fuzzphony\Bundle\Command\WorkerCommand;
use Fuzzphony\Bundle\FuzzphonyBundle;
use Fuzzphony\Bundle\Security\LinkAuthorization;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\RecordLinkage\Attribute\AsLinkProfile;
use Fuzzphony\RecordLinkage\Dedupe\DedupeSchema;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistryFactory;
use Fuzzphony\RecordLinkage\Doctor\LinkageDoctor;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Weights\PostgresWeights;
use Fuzzphony\RecordLinkage\Weights\WeightsProvider;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/** The opt-in of record linkage: without `fuzzphony.linkage` the container has nothing of it; with it, the profile registry, the linker, the weights provider and fuzzphony:linkage:match. */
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

    private function assertNoNullArgument(Definition $definition, string $where): void
    {
        foreach ($definition->getArguments() as $position => $argument) {
            self::assertNotNull($argument, sprintf('%s: %s argument #%d is null', $where, $definition->getClass(), $position + 1));
            if ($argument instanceof Definition) {
                $this->assertNoNullArgument($argument, $where);
            }
        }
    }

    public function testLinkageWithoutAPepperIsAConfigurationError(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('fuzzphony.linkage.pepper is required');
        $this->buildContainer(['linkage' => null]);
    }

    public function testTheKernelSecretIsAPepperOnlyWhenNamedExplicitly(): void
    {
        $container = $this->buildContainer(['linkage' => ['pepper' => '%kernel.secret%']]);

        self::assertSame(['%kernel.secret%'], $container->getDefinition('fuzzphony.linkage.pepper')->getArguments());
    }

    public function testNoLinkageServiceIsBuiltWithANullArgument(): void
    {
        // The Names inline service is built once per consumer: a shared configurator is consumed by its first use and the
        // later consumers got null (WeightsStore::__construct(): Argument #2 ($names) must be of type Names, null given).
        $container = $this->buildContainer(['linkage' => ['pepper' => 'test-pepper']]);
        $checked = 0;
        foreach ($container->getDefinitions() as $id => $definition) {
            if (!str_starts_with($id, 'fuzzphony.linkage.')) {
                continue;
            }
            foreach ($definition->getArguments() as $position => $argument) {
                if (str_starts_with($id, 'fuzzphony.linkage.linker') && 4 === $position) {
                    continue; // the optional LinkAuthorizer is null without authorization
                }
                self::assertNotNull($argument, sprintf('%s: argument #%d is null', $id, $position + 1));
                ++$checked;
            }
        }
        foreach ([SchemaCommand::class, DoctorCommand::class] as $command) {
            foreach ($container->getDefinition($command)->getArguments() as $argument) {
                foreach (is_array($argument) ? $argument : [$argument] as $inline) {
                    if ($inline instanceof Definition) {
                        $this->assertNoNullArgument($inline, $command);
                    }
                }
            }
        }
        self::assertGreaterThan(5, $checked);
    }

    public function testTheKeyAddsExactlyTheLinkageServices(): void
    {
        $without = $this->everything($this->buildContainer());
        $with = $this->everything($this->buildContainer(['linkage' => ['pepper' => 'test-pepper']]));

        $added = array_keys(array_diff_key($with, $without));
        sort($added);
        self::assertSame([
            'alias:' . ProfileRegistry::class,
            'alias:' . Linker::class,
            'alias:' . WeightsProvider::class,
            'service:' . LinkageAdviseCommand::class,
            'service:' . LinkageAuditCommand::class,
            'service:' . LinkageDecideCommand::class,
            'service:' . LinkageDecideWhereCommand::class,
            'service:' . LinkageDedupeCommand::class,
            'service:' . LinkageErasedCommand::class,
            'service:' . LinkageEvaluateCommand::class,
            'service:' . LinkageForgetCommand::class,
            'service:' . LinkageGoldenCommand::class,
            'service:' . LinkageGoldenExportCommand::class,
            'service:' . LinkageIncrementalCommand::class,
            'service:' . LinkageMatchCommand::class,
            'service:' . LinkageNextLabelsCommand::class,
            'service:' . LinkagePlacesCheckCommand::class,
            'service:' . LinkagePlacesCompareCommand::class,
            'service:' . LinkagePurgeCommand::class,
            'service:' . LinkageRefitCommand::class,
            'service:' . LinkageReviewCommand::class,
            'service:' . LinkageSubjectCommand::class,
            'service:' . LinkageTrainCommand::class,
            'service:' . LinkageWeightsCommand::class,
            'service:' . LinkageWhyCommand::class,
            'service:fuzzphony.linkage.dedupe',
            'service:fuzzphony.linkage.freshness',
            'service:fuzzphony.linkage.incremental',
            'service:fuzzphony.linkage.incremental_job',
            'service:fuzzphony.linkage.index_requirements',
            'service:fuzzphony.linkage.linker',
            'service:fuzzphony.linkage.linker.admin',
            'service:fuzzphony.linkage.linker.operator',
            'service:fuzzphony.linkage.pepper',
            'service:fuzzphony.linkage.privacy',
            'service:fuzzphony.linkage.profiles',
            'service:fuzzphony.linkage.purge',
            'service:fuzzphony.linkage.retrain',
            'service:fuzzphony.linkage.store',
            'service:fuzzphony.linkage.trainer',
            'service:fuzzphony.linkage.weights',
            'tag:' . LinkageAdviseCommand::class . ':console.command',
            'tag:' . LinkageAuditCommand::class . ':console.command',
            'tag:' . LinkageDecideCommand::class . ':console.command',
            'tag:' . LinkageDecideWhereCommand::class . ':console.command',
            'tag:' . LinkageDedupeCommand::class . ':console.command',
            'tag:' . LinkageErasedCommand::class . ':console.command',
            'tag:' . LinkageEvaluateCommand::class . ':console.command',
            'tag:' . LinkageForgetCommand::class . ':console.command',
            'tag:' . LinkageGoldenCommand::class . ':console.command',
            'tag:' . LinkageGoldenExportCommand::class . ':console.command',
            'tag:' . LinkageIncrementalCommand::class . ':console.command',
            'tag:' . LinkageMatchCommand::class . ':console.command',
            'tag:' . LinkageNextLabelsCommand::class . ':console.command',
            'tag:' . LinkagePlacesCheckCommand::class . ':console.command',
            'tag:' . LinkagePlacesCompareCommand::class . ':console.command',
            'tag:' . LinkagePurgeCommand::class . ':console.command',
            'tag:' . LinkageRefitCommand::class . ':console.command',
            'tag:' . LinkageReviewCommand::class . ':console.command',
            'tag:' . LinkageSubjectCommand::class . ':console.command',
            'tag:' . LinkageTrainCommand::class . ':console.command',
            'tag:' . LinkageWeightsCommand::class . ':console.command',
            'tag:' . LinkageWhyCommand::class . ':console.command',
            'tag:fuzzphony.linkage.incremental_job:monolog.logger',
            'tag:fuzzphony.linkage.purge:monolog.logger',
            'tag:fuzzphony.linkage.retrain:monolog.logger',
            'tag:fuzzphony.linkage.weights:kernel.reset',
        ], $added);
        self::assertSame([], array_diff_key($without, $with), 'and removes nothing');
        self::assertSame([], array_diff_assoc(array_intersect_key($with, $without), $without), 'and changes nothing else');
    }

    public function testOnlyWithTheKeyTheSchemaGrantsAndDoctorCarryTheLinkageObjects(): void
    {
        $without = $this->buildContainer();
        $with = $this->buildContainer(['linkage' => ['pepper' => 'test-pepper']]);

        self::assertCount(3, $without->getDefinition(SchemaCommand::class)->getArguments(), 'the same arguments as before linkage existed');
        self::assertCount(8, $without->getDefinition(DoctorCommand::class)->getArguments(), 'the linkage slot stays null, then the server build and the locale checks');
        self::assertNull($without->getDefinition(DoctorCommand::class)->getArgument(5));
        self::assertCount(2, self::inline($without->getDefinition(SchemaCommand::class)->getArgument(2))->getArguments(), 'grants without the weights table');

        self::assertCount(4, $with->getDefinition(SchemaCommand::class)->getArguments());
        self::assertSame([DedupeSchema::class, 'plan'], self::inline($with->getDefinition(SchemaCommand::class)->getArgument(3))->getFactory());
        self::assertTrue(self::inline($with->getDefinition(SchemaCommand::class)->getArgument(2))->getArgument(2));
        self::assertSame(LinkageDoctor::class, self::inline($with->getDefinition(DoctorCommand::class)->getArgument(5))->getClass());
        self::assertSame(PostgresWeights::class, $with->getDefinition('fuzzphony.linkage.weights')->getClass());
        self::assertSame('fuzzphony.connection', self::ref($with->getDefinition('fuzzphony.linkage.weights')->getArgument(0)), 'lookups read the weights with the search role');
        self::assertSame('fuzzphony', self::ref($with->getDefinition('fuzzphony.linkage.trainer')->getArgument(0)), 'without an admin connection, the one everything shares');
        self::assertCount(6, $without->getDefinition('fuzzphony.engine')->getArguments(), 'no index requirements without linkage');
        self::assertSame('fuzzphony.linkage.index_requirements', self::ref($with->getDefinition('fuzzphony.engine')->getArgument(6)), 'the engine builds and checks the trigram GINs profiles ask for');
    }

    public function testTheWorkerRetrainsByDefaultAndOnlyWithLinkage(): void
    {
        self::assertCount(4, $this->buildContainer()->getDefinition(WorkerCommand::class)->getArguments(), 'without linkage the worker is wired as before');
        self::assertFalse($this->buildContainer()->has('fuzzphony.linkage.retrain'));

        $with = $this->buildContainer(['linkage' => ['pepper' => 'test-pepper']]);
        $jobs = $with->getDefinition(WorkerCommand::class)->getArgument(4);
        self::assertIsArray($jobs);
        self::assertSame('fuzzphony.linkage.retrain', self::ref($jobs[0]));
        $schedule = self::inline($with->getDefinition('fuzzphony.linkage.retrain')->getArgument(5));
        self::assertSame([3600, 1, null], $schedule->getArguments());

        $custom = $this->buildContainer(['linkage' => ['pepper' => 'test-pepper', 'retrain' => ['interval' => 600, 'max_per_day' => 2, 'window' => '02:00-05:00']]]);
        self::assertSame([600, 2, '02:00-05:00'], self::inline($custom->getDefinition('fuzzphony.linkage.retrain')->getArgument(5))->getArguments());

        self::assertSame('fuzzphony.linkage.purge', self::ref($jobs[1]), 'the retention purge, default on');
        self::assertSame('fuzzphony.linkage.incremental_job', self::ref($jobs[2]), 'the incremental job: it does nothing without a profile that opted in');
        $purge = self::inline($with->getDefinition('fuzzphony.linkage.purge')->getArgument(1));
        self::assertSame([3600, 1, null, 'fuzzphony.linkage.retention'], $purge->getArguments());

        $off = $this->buildContainer(['linkage' => ['pepper' => 'test-pepper', 'retrain' => false]]);
        self::assertFalse($off->has('fuzzphony.linkage.retrain'));
        $jobs = $off->getDefinition(WorkerCommand::class)->getArgument(4);
        self::assertIsArray($jobs);
        self::assertSame(['fuzzphony.linkage.purge', 'fuzzphony.linkage.incremental_job'], array_map(self::ref(...), $jobs));
        $none = $this->buildContainer(['linkage' => ['pepper' => 'test-pepper', 'retrain' => false, 'retention' => false]]);
        self::assertFalse($none->has('fuzzphony.linkage.purge'));
        self::assertTrue($none->has('fuzzphony.linkage.privacy'), 'fuzzphony:linkage:purge stays');
        $noneJobs = $none->getDefinition(WorkerCommand::class)->getArgument(4);
        self::assertIsArray($noneJobs);
        self::assertSame(['fuzzphony.linkage.incremental_job'], array_map(self::ref(...), $noneJobs));
        self::assertTrue($off->has('fuzzphony.linkage.freshness'), 'train --if-stale stays');
    }

    public function testNullKeepsOrphanDecisionsAndReviewEntriesForever(): void
    {
        $container = $this->buildContainer(['linkage' => ['pepper' => 'test-pepper', 'retention' => ['orphan_decisions_days' => null, 'review_days' => null, 'decisions_days' => null, 'clusters_days' => null]]]);

        $policy = self::inline($container->getDefinition('fuzzphony.linkage.privacy')->getArgument(3));
        self::assertSame(730, $policy->getArgument(0));
        self::assertNull($policy->getArgument(1), 'orphan decisions: null = keep');
        self::assertNull($policy->getArgument(2), 'review entries: null = keep');
    }

    public function testARetentionPeriodBelowOneDayIsRefused(): void
    {
        $this->expectException(\Symfony\Component\Config\Definition\Exception\InvalidConfigurationException::class);
        $this->expectExceptionMessage('integer of at least 1');

        $this->buildContainer(['linkage' => ['pepper' => 'test-pepper', 'retention' => ['review_days' => 0]]]);
    }

    public function testAWrongRetrainWindowFailsTheContainerBuild(): void
    {
        $this->expectException(\Fuzzphony\Core\Exception\InvalidConfiguration::class);

        $this->buildContainer(['linkage' => ['pepper' => 'test-pepper', 'retrain' => ['window' => 'night']]]);
    }

    private static function inline(mixed $argument): \Symfony\Component\DependencyInjection\Definition
    {
        self::assertInstanceOf(\Symfony\Component\DependencyInjection\Definition::class, $argument);

        return $argument;
    }

    public function testTheLinkerAsksTheVoterOnlyWithAuthorizationAndTheCommandUsesTheOperatorGate(): void
    {
        $plain = $this->buildContainer(['linkage' => ['pepper' => 'test-pepper']]);
        self::assertNull($plain->getDefinition('fuzzphony.linkage.linker')->getArgument(4));
        self::assertFalse($plain->hasDefinition('fuzzphony.linkage.authorizer'));
        self::assertSame('fuzzphony.operator', self::ref($plain->getDefinition('fuzzphony.linkage.linker.operator')->getArgument(0)));
        self::assertSame('fuzzphony.linkage.linker.operator', self::ref($plain->getDefinition(LinkageMatchCommand::class)->getArgument(0)));
        self::assertTrue($plain->getAlias(Linker::class)->isPublic());

        $guarded = $this->buildContainer(['linkage' => ['pepper' => 'test-pepper'], 'authorization' => ['enabled' => true]]);
        self::assertSame(LinkAuthorization::class, $guarded->getDefinition('fuzzphony.linkage.authorizer')->getClass());
        self::assertSame('fuzzphony.linkage.authorizer', self::ref($guarded->getDefinition('fuzzphony.linkage.linker')->getArgument(4)));
        self::assertNull($guarded->getDefinition('fuzzphony.linkage.linker.operator')->getArgument(4));
        self::assertFalse($this->buildContainer(['authorization' => ['enabled' => true]])->hasDefinition('fuzzphony.linkage.authorizer'));
    }

    private static function ref(mixed $argument): string
    {
        self::assertInstanceOf(\Symfony\Component\DependencyInjection\Reference::class, $argument);

        return (string) $argument;
    }

    public function testTheRegistryServiceTakesTheYamlProfilesAndTheTaggedClasses(): void
    {
        $container = $this->buildContainer(['linkage' => ['pepper' => 'test-pepper', 'locale_paths' => ['%kernel.project_dir%/x'], 'profiles' => ['person' => self::PROFILE]]]);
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

        $this->buildContainer(['linkage' => ['pepper' => 'test-pepper', 'profiles' => ['person' => ['index' => 'people', 'locales' => ['hu'], 'compare' => ['name' => 'persn_name'], 'block' => ['name']]]]]);
    }

    public function testAProfileThatIsNotAMapFailsTheContainerBuild(): void
    {
        $this->expectException(InvalidDefinition::class);

        $this->buildContainer(['linkage' => ['pepper' => 'test-pepper', 'profiles' => ['person' => 'people']]]);
    }

    public function testAnUnknownLinkageKeyIsRejectedByTheTree(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->buildContainer(['linkage' => ['pepper' => 'test-pepper', 'profile' => []]]);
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
