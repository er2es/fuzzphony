<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle;

use Doctrine\DBAL\Connection as DbalConnection;
use Fuzzphony\Bundle\FuzzphonyBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The whole service graph the bundle registers, for the main shapes of configuration, pinned to a reviewed snapshot (tests/Unit/Bundle/snapshots):
 * every argument, tag, visibility and alias of every service. A dropped or changed argument of a console command, a guard or a job changes the snapshot.
 */
final class FuzzphonyBundleWiringMutationTest extends TestCase
{
    private const array PROFILE = [
        'index' => 'people',
        'locales' => ['hu', 'en'],
        'compare' => ['name' => ['comparator' => 'person_name'], 'born' => ['comparator' => 'date']],
        'block' => ['born'],
    ];

    /** @return iterable<string, array{0: string, 1: array<string, mixed>}> */
    public static function configurations(): iterable
    {
        yield 'minimal' => ['minimal', []];
        yield 'linkage-defaults' => ['linkage-defaults', ['linkage' => ['pepper' => 'p', 'profiles' => ['people' => self::PROFILE]]]];
        yield 'linkage-off-switches' => ['linkage-off-switches', ['linkage' => ['pepper' => 'p', 'profiles' => ['people' => self::PROFILE], 'retrain' => false, 'retention' => false]]];
        yield 'everything' => ['everything', [
            'connections' => ['worker' => 'worker', 'admin' => 'admin'],
            'schema' => 'fz',
            'extension_schema' => 'ext',
            'worker' => ['batch_size' => 77, 'idle_sleep' => 2.5],
            'search_log' => ['enabled' => true, 'retention_days' => 33, 'ip' => 'masked'],
            'authorization' => ['enabled' => true, 'index_attribute' => 'ROLE_SEARCH'],
            'rate_limit' => ['limiter' => 'search', 'per' => 'user'],
            'actor' => ['tenant' => 'account.id', 'user' => 'userIdentifier'],
            'linkage' => [
                'pepper' => 'p',
                'profiles' => ['people' => self::PROFILE],
                'locale_paths' => ['/loc/a', '/loc/b'],
                'gazetteer_paths' => ['/gaz/a'],
                'retrain' => ['interval' => 600, 'max_per_day' => 3, 'window' => '02:00-05:00'],
                'training' => ['frequent_values' => ['floor' => 60]],
                'retention' => ['audit_days' => 400, 'orphan_decisions_days' => 12, 'review_days' => 90, 'decisions_days' => 500, 'clusters_days' => 800, 'membership_days' => 77, 'max_rows' => 5000, 'interval' => 1800, 'window' => '01:00-03:00'],
            ],
        ]];
        yield 'frequent-values-off' => ['frequent-values-off', ['linkage' => ['pepper' => 'p', 'profiles' => ['people' => self::PROFILE], 'training' => ['frequent_values' => false]]]];
        yield 'ip-limit' => ['ip-limit', ['rate_limit' => ['per' => 'ip'], 'search_log' => ['ip' => 'full']]];
    }

    /** @param array<string, mixed> $config */
    #[DataProvider('configurations')]
    public function testTheServiceGraphMatchesTheReviewedSnapshot(string $name, array $config): void
    {
        $actual = json_encode($this->dump($config), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR) . "\n";
        // The snapshots were recorded with the project at /work; keep the test independent of the checkout path.
        $actual = str_replace(json_encode(dirname(__DIR__, 3), \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR), '"/work"', $actual);
        $file = __DIR__ . '/snapshots/wiring-' . $name . '.json';
        if (getenv('FUZZPHONY_WRITE_SNAPSHOTS') === '1') {
            file_put_contents($file, $actual);
        }

        self::assertStringEqualsFile($file, $actual);
    }

    public function testDoctrineConnectionNamesAreRecordedOnceAndAsAList(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $container->setParameter('kernel.cache_dir', sys_get_temp_dir());
        $container->setParameter('kernel.project_dir', dirname(__DIR__, 3));
        $container->registerExtension(new class extends Extension {
            #[\Override]
            public function load(array $configs, ContainerBuilder $container): void {}

            #[\Override]
            public function getAlias(): string
            {
                return 'doctrine';
            }
        });
        $extension = new FuzzphonyBundle()->getContainerExtension();
        self::assertInstanceOf(PrependExtensionInterface::class, $extension);
        $container->registerExtension($extension);
        // the names come out as a, a, b: the repeated one is dropped and the list must close the gap it leaves
        $container->loadFromExtension('doctrine', ['dbal' => ['connections' => ['a' => []], 'default_connection' => 'a']]);
        $container->loadFromExtension('doctrine', ['dbal' => ['connections' => ['b' => []]]]);
        $extension->prepend($container);

        self::assertSame(['a', 'b'], $container->getParameter('fuzzphony.dbal_connections'));
    }

    public function testANumericDoctrineConnectionNameIsAcceptedAsAString(): void
    {
        $container = $this->container();
        $container->setParameter('fuzzphony.dbal_connections', ['default', 5]);
        $container->register('doctrine.dbal.5_connection', DbalConnection::class)->setSynthetic(true)->setPublic(true);
        $extension = new FuzzphonyBundle()->getContainerExtension() ?? self::fail();
        $container->registerExtension($extension);
        $extension->load([['connections' => ['admin' => '5']]], $container);

        self::assertTrue($container->hasDefinition('fuzzphony.admin'));
    }

    public function testPathListsReachTheRegistryFactoryAsLists(): void
    {
        $container = $this->container();
        $extension = new FuzzphonyBundle()->getContainerExtension() ?? self::fail();
        $container->registerExtension($extension);
        $extension->load([['linkage' => ['pepper' => 'p', 'locale_paths' => ['x' => '/loc'], 'gazetteer_paths' => ['y' => '/gaz']]]], $container);
        $arguments = $container->getDefinition('fuzzphony.linkage.profiles')->getArguments();

        self::assertSame([0 => '/loc'], $arguments[2]);
        self::assertSame([0 => '/gaz'], $arguments[4]);
    }

    public function testRetrainAndRetentionWithoutAnEnabledKeyAreOn(): void
    {
        // loadExtension() called with a raw array (no tree, so no `enabled` key): a section that is present is on
        $container = $this->container();
        $instanceof = [];
        $configurator = new ContainerConfigurator($container, new PhpFileLoader($container, new FileLocator()), $instanceof, __FILE__, __FILE__);
        new FuzzphonyBundle()->loadExtension(['linkage' => ['pepper' => 'p', 'retrain' => ['interval' => 10], 'retention' => ['interval' => 20]]], $configurator, $container);

        self::assertTrue($container->hasDefinition('fuzzphony.linkage.retrain'));
        self::assertTrue($container->hasDefinition('fuzzphony.linkage.purge'));
        $worker = $container->getDefinition(\Fuzzphony\Bundle\Command\WorkerCommand::class)->getArgument(4);
        self::assertIsArray($worker);
        self::assertCount(3, $worker);
    }

    public function testMissingValuesOfARawConfigurationFallBackToTheDocumentedDefaults(): void
    {
        $container = $this->container();
        $instanceof = [];
        $configurator = new ContainerConfigurator($container, new PhpFileLoader($container, new FileLocator()), $instanceof, __FILE__, __FILE__);
        new FuzzphonyBundle()->loadExtension(['linkage' => ['pepper' => 'p', 'retrain' => [], 'retention' => [], 'training' => ['frequent_values' => []]]], $configurator, $container);

        $arguments = static function (mixed $inline): array {
            self::assertInstanceOf(Definition::class, $inline);

            return $inline->getArguments();
        };
        self::assertSame([3600, 1, null], $arguments($container->getDefinition('fuzzphony.linkage.retrain')->getArgument(5)));
        self::assertSame([3600, 1, null, 'fuzzphony.linkage.retention'], $arguments($container->getDefinition('fuzzphony.linkage.purge')->getArgument(1)));
        self::assertSame(['$frequencyFloor' => 50, '$frequentValues' => true], $arguments($container->getDefinition('fuzzphony.linkage.retrain')->getArgument(6)));
        self::assertSame([730, 30, 180, null, null, 10000, 365], $arguments($container->getDefinition('fuzzphony.linkage.privacy')->getArgument(3)));
    }

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        foreach (['kernel.environment' => 'test', 'kernel.debug' => false, 'kernel.project_dir' => dirname(__DIR__, 3), 'kernel.cache_dir' => sys_get_temp_dir(), 'kernel.build_dir' => sys_get_temp_dir()] as $name => $value) {
            $container->setParameter($name, $value);
        }
        foreach (['default', 'worker', 'admin'] as $connection) {
            $container->register(sprintf('doctrine.dbal.%s_connection', $connection), DbalConnection::class)->setSynthetic(true)->setPublic(true);
        }
        $container->register('logger', \Psr\Log\LoggerInterface::class)->setSynthetic(true)->setPublic(true);

        return $container;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function dump(array $config): array
    {
        $container = $this->container();
        $extension = new FuzzphonyBundle()->getContainerExtension() ?? self::fail();
        $container->registerExtension($extension);
        $extension->load([$config], $container);

        $services = [];
        foreach ($container->getDefinitions() as $id => $definition) {
            $services[$id] = $this->describe($definition);
        }
        ksort($services);
        $aliases = [];
        foreach ($container->getAliases() as $id => $alias) {
            $aliases[$id] = (string) $alias . ($alias->isPublic() ? ' (public)' : '');
        }
        ksort($aliases);

        return ['services' => $services, 'aliases' => $aliases];
    }

    /** @return array<string, mixed> */
    private function describe(Definition $definition): array
    {
        $factory = $definition->getFactory();

        return array_filter([
            'class' => $definition->getClass(),
            'factory' => is_array($factory) ? $this->value($factory) : $factory,
            'arguments' => $this->value($definition->getArguments()),
            'calls' => $this->value($definition->getMethodCalls()),
            'tags' => $definition->getTags(),
            'public' => $definition->isPublic(),
            'autoconfigure' => $definition->isAutoconfigured(),
            'autowire' => $definition->isAutowired(),
            'synthetic' => $definition->isSynthetic(),
        ], static fn(mixed $v): bool => $v !== null && $v !== [] && $v !== '' && $v !== false);
    }

    private function value(mixed $value): mixed
    {
        return match (true) {
            $value instanceof TaggedIteratorArgument => ['tagged_iterator' => $value->getTag()],
            $value instanceof ServiceClosureArgument => ['closure' => $this->value($value->getValues())],
            $value instanceof Reference => ['ref' => (string) $value, 'invalid' => $value->getInvalidBehavior()],
            $value instanceof Definition => ['inline' => $this->describe($value)],
            is_array($value) => array_map($this->value(...), $value),
            default => $value,
        };
    }
}
