<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle;

use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\ORM\EntityManagerInterface;
use Fuzzphony\Bridge\Doctrine\EntityLoader;
use Fuzzphony\Bundle\ApiPlatform\FuzzphonySearchFilter;
use Fuzzphony\Bundle\Command\DoctorCommand;
use Fuzzphony\Bundle\Command\ReindexCommand;
use Fuzzphony\Bundle\Command\SchemaCommand;
use Fuzzphony\Bundle\Command\SearchCommand;
use Fuzzphony\Bundle\Command\VocabularyPruneCommand;
use Fuzzphony\Bundle\Command\WizardCommand;
use Fuzzphony\Bundle\Command\WorkerCommand;
use Fuzzphony\Bundle\FuzzphonyBundle;
use Fuzzphony\Bundle\Messenger\MessengerRefreshDispatcher;
use Fuzzphony\Bundle\Observability\MetricsCollectorFactory;
use Fuzzphony\Bundle\Twig\SearchComponent;
use Fuzzphony\Core\Engine\Engine;
use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Observability\MetricsCollector;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Sync\ImmediateRefreshDispatcher;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * FuzzphonyBundle wires config -> services via AbstractBundle::configure()/loadExtension(). These tests
 * build a real ContainerBuilder, register the bundle's own extension on it (the same mechanism a real
 * Symfony kernel uses), and inspect/compile it — rather than mocking DI, which would just test the mock.
 *
 * Doctrine ORM's conditional wiring ($builder->hasExtension('doctrine')) is genuinely togglable here: a
 * fake "doctrine" extension is registered only for the "with ORM" container. The Messenger, API Platform
 * and UX Live Component branches, by contrast, are gated by interface_exists()/class_exists() against
 * packages that are actually installed for the whole test run, so only their "installed" (positive) path
 * can be exercised in-process; see the class doc for the specific tests and the final report for details.
 */
final class FuzzphonyBundleTest extends TestCase
{
    public function testValidConfigProcessesWithoutError(): void
    {
        $container = $this->buildContainer(withOrm: false, config: [
            'connection' => 'default',
            'extension_schema' => 'public',
            'worker' => ['batch_size' => 250, 'idle_sleep' => 0.5],
            'indexes' => ['products' => ['thresholds' => ['relevance' => ['min_score' => 0.05]]]],
        ]);

        self::assertTrue($container->hasDefinition('fuzzphony'));
    }

    public function testTheSchemaReachesTheEngineAndTheIntrospector(): void
    {
        $default = $this->buildContainer(withOrm: false);
        $custom = $this->buildContainer(withOrm: false, config: ['schema' => 'fuzzphony', 'extension_schema' => 'extensions']);
        $empty = $this->buildContainer(withOrm: false, config: ['schema' => '']);

        self::assertSame('public', $default->getDefinition('fuzzphony.engine')->getArgument(2));
        self::assertSame('public', $default->getDefinition('fuzzphony.introspector')->getArgument(1));
        self::assertSame('extensions', $custom->getDefinition('fuzzphony.engine')->getArgument(1));
        self::assertSame('fuzzphony', $custom->getDefinition('fuzzphony.engine')->getArgument(2));
        self::assertSame('fuzzphony', $custom->getDefinition('fuzzphony.introspector')->getArgument(1));
        self::assertSame('public', $empty->getDefinition('fuzzphony.engine')->getArgument(2), 'an empty schema falls back to public');
    }

    public function testAnInvalidSchemaFailsTheContainerBuild(): void
    {
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage('Invalid schema "bad name": use a plain identifier such as "fuzzphony".');

        $this->buildContainer(withOrm: false, config: ['schema' => 'bad name']);
    }

    public function testInvalidConfigIsRejectedWithAClearError(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageMatches('/worker\.batch_size/');

        $this->buildContainer(withOrm: false, config: ['worker' => ['batch_size' => 0]]);
    }

    public function testCoreServicesAreWiredAndAutowireable(): void
    {
        $container = $this->buildContainer(withOrm: false);
        $container->compile();
        $container->set('doctrine.dbal.default_connection', self::createStub(DbalConnection::class));
        $container->set('logger', self::createStub(\Psr\Log\LoggerInterface::class));

        $fuzzphony = $container->get(Fuzzphony::class);
        self::assertInstanceOf(Fuzzphony::class, $fuzzphony);
        self::assertInstanceOf(PostgresEngine::class, $fuzzphony->engine());
        self::assertInstanceOf(IndexRegistry::class, $fuzzphony->registry());
        self::assertInstanceOf(Engine::class, $container->get(Engine::class));
    }

    public function testOrmServicesAreRegisteredWhenDoctrineIsPresent(): void
    {
        $container = $this->buildContainer(withOrm: true);

        self::assertTrue($container->hasDefinition('fuzzphony.discovery'));
        self::assertTrue($container->hasDefinition('fuzzphony.entity_loader'));
        self::assertTrue($container->hasDefinition('fuzzphony.orm_sync_listener'));
        self::assertTrue($container->hasAlias(EntityLoader::class));

        $container->compile();
        $container->set('doctrine.dbal.default_connection', self::createStub(DbalConnection::class));
        // building the loader builds the registry, which asks the entity manager for its mapped classes (none here; an untyped stub on the oldest Doctrine would return null)
        $metadataFactory = self::createStub(\Doctrine\ORM\Mapping\ClassMetadataFactory::class);
        $metadataFactory->method('getAllMetadata')->willReturn([]);
        $entityManager = self::createStub(EntityManagerInterface::class);
        $entityManager->method('getMetadataFactory')->willReturn($metadataFactory);
        $container->set('doctrine.orm.entity_manager', $entityManager);
        $container->set('logger', self::createStub(\Psr\Log\LoggerInterface::class));
        self::assertInstanceOf(EntityLoader::class, $container->get(EntityLoader::class));
    }

    public function testOrmServicesAreSkippedWhenDoctrineIsAbsent(): void
    {
        $container = $this->buildContainer(withOrm: false);

        self::assertFalse($container->hasDefinition('fuzzphony.discovery'));
        self::assertFalse($container->hasDefinition('fuzzphony.entity_loader'));
        self::assertFalse($container->hasDefinition('fuzzphony.orm_sync_listener'));
        self::assertFalse($container->hasAlias(EntityLoader::class));
    }

    public function testDiscoverEntitiesFalseStopsTheRegistryFromUsingDiscoveryEvenWithOrm(): void
    {
        $withDiscovery = $this->buildContainer(withOrm: true);
        $withoutDiscovery = $this->buildContainer(withOrm: true, config: ['discover_entities' => false]);

        // The discovery service is registered either way; only whether the registry factory is handed
        // it changes. That's the actual conditional documented in RegistryFactory's constructor.
        self::assertTrue($withDiscovery->hasDefinition('fuzzphony.discovery'));
        self::assertTrue($withoutDiscovery->hasDefinition('fuzzphony.discovery'));

        self::assertInstanceOf(Reference::class, $withDiscovery->getDefinition('fuzzphony.registry')->getArgument(1));
        self::assertNull($withoutDiscovery->getDefinition('fuzzphony.registry')->getArgument(1));
    }

    public function testTheDiscoveredIndexesAreCachedOutsideDebugModeOnly(): void
    {
        $prod = $this->buildContainer(withOrm: true)->getDefinition('fuzzphony.registry')->getArgument(2);
        $debug = $this->buildContainer(withOrm: true, debug: true)->getDefinition('fuzzphony.registry')->getArgument(2);
        $noDiscovery = $this->buildContainer(withOrm: true, config: ['discover_entities' => false])->getDefinition('fuzzphony.registry')->getArgument(2);
        $noOrm = $this->buildContainer(withOrm: false)->getDefinition('fuzzphony.registry')->getArgument(2);

        self::assertInstanceOf(Reference::class, $prod);
        self::assertSame('cache.system', (string) $prod);
        self::assertNull($debug, 'in debug mode an edited attribute must show up on the next request');
        // the pool is also the cache of the definition classes (services with #[AsIndexDefinition]), which need neither the ORM nor the discovery;
        // without discovery the registry factory never touches it for entities
        self::assertInstanceOf(Reference::class, $noDiscovery);
        self::assertInstanceOf(Reference::class, $noOrm);
        self::assertSame('cache.system', (string) $noDiscovery);
        self::assertSame('cache.system', (string) $noOrm);
        self::assertInstanceOf(\Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument::class, $this->buildContainer(withOrm: false)->getDefinition('fuzzphony.registry')->getArgument(6), 'the definition classes are handed over lazily');
    }

    public function testTheRegistryCacheServesTheWebOnlyUnlessTheTestSeamIsSet(): void
    {
        self::assertFalse($this->buildContainer(withOrm: true)->getDefinition('fuzzphony.registry')->getArgument(3), 'the default: a command always discovers fresh');
        self::assertFalse($this->buildContainer(withOrm: true, registryCacheInCli: false)->getDefinition('fuzzphony.registry')->getArgument(3));
        self::assertTrue($this->buildContainer(withOrm: true, registryCacheInCli: true)->getDefinition('fuzzphony.registry')->getArgument(3), 'the seam of the real-kernel test');
    }

    public function testTheEngineIsNotResetOnKernelReset(): void
    {
        $engine = $this->buildContainer(withOrm: false)->getDefinition('fuzzphony.engine');

        // a long-lived worker keeps the engine's per-process caches on purpose (the prepared synonym lookup, the stop-word
        // answers): resetting them on every request would cost them back. PostgresEngine::resetCaches() is a manual hook.
        self::assertSame([], $engine->getTag('kernel.reset'));
    }

    public function testAsyncOrmSyncWiresTheMessengerDispatcher(): void
    {
        $container = $this->buildContainer(withOrm: false, config: ['orm_sync' => ['async' => true]]);

        self::assertSame(MessengerRefreshDispatcher::class, $container->getDefinition('fuzzphony.refresh_dispatcher')->getClass());
    }

    public function testSyncOrmSyncWiresTheImmediateDispatcherByDefault(): void
    {
        $container = $this->buildContainer(withOrm: false);

        self::assertSame(ImmediateRefreshDispatcher::class, $container->getDefinition('fuzzphony.refresh_dispatcher')->getClass());
    }

    /** symfony/messenger is installed for the whole test run, so only this positive path is testable in-process. */
    public function testMessengerHandlerIsRegisteredBecauseMessengerIsInstalled(): void
    {
        self::assertTrue(interface_exists(MessageBusInterface::class));

        $container = $this->buildContainer(withOrm: false);

        self::assertTrue($container->hasDefinition('fuzzphony.messenger.refresh_handler'));
        self::assertTrue($container->getDefinition('fuzzphony.messenger.refresh_handler')->hasTag('messenger.message_handler'));
    }

    /** api-platform/doctrine-orm is installed for the whole test run, so only this positive path is testable in-process. */
    public function testApiPlatformFilterIsRegisteredBecauseApiPlatformIsInstalled(): void
    {
        self::assertTrue(interface_exists(FilterInterface::class));

        $container = $this->buildContainer(withOrm: false);

        self::assertTrue($container->hasDefinition(FuzzphonySearchFilter::class));
        self::assertTrue($container->getDefinition(FuzzphonySearchFilter::class)->hasTag('api_platform.filter'));
    }

    /** symfony/ux-live-component is installed for the whole test run, so only this positive path is testable in-process. */
    public function testLiveComponentIsRegisteredBecauseUxLiveComponentIsInstalled(): void
    {
        self::assertTrue(class_exists(\Symfony\UX\LiveComponent\Attribute\AsLiveComponent::class));

        $container = $this->buildContainer(withOrm: false);

        self::assertTrue($container->hasDefinition(SearchComponent::class));
        self::assertTrue($container->getDefinition(SearchComponent::class)->isAutoconfigured());
    }

    /**
     * promphp/prometheus_client_php is installed for the whole test run (so only the
     * class_exists() half of the gate is fixed here), but the Prometheus branch also requires the
     * apcu extension to be loaded and enabled (its storage adapter's own constructor throws
     * otherwise — PHP's CLI SAPI commonly ships with apc.enable_cli=0, so this cannot be assumed
     * the way the other class_exists()-only gates in this file can). Assert whichever branch this
     * environment actually takes, rather than hardcoding one.
     */
    /**
     * Which concrete MetricsCollector this resolves to is decided at runtime by
     * MetricsCollectorFactory (its own tests cover both branches) — CLI and FPM share this
     * compiled container but commonly disagree about apcu, so the definition itself only wires
     * the factory call, never bakes in one class or the other.
     */
    public function testMetricsServiceIsWiredThroughTheRuntimeFactory(): void
    {
        $container = $this->buildContainer(withOrm: false);

        $definition = $container->getDefinition('fuzzphony.metrics');
        self::assertSame([MetricsCollectorFactory::class, 'create'], $definition->getFactory());
        self::assertEquals([new Reference('logger')], $definition->getArguments());
        self::assertSame('fuzzphony.metrics', (string) $container->getAlias(MetricsCollector::class));
    }

    /**
     * Without its own channel, LoggingMetricsCollector's lines are unroutable and
     * unfilterable noise mixed into the app's default channel. MonologBundle's compiler pass
     * rewrites a `monolog.logger`-tagged service's `logger` reference to `monolog.logger.<channel>`
     * — harmless metadata when MonologBundle isn't installed, since nothing reads the tag then.
     */
    public function testMetricsServiceIsTaggedWithItsOwnMonologChannel(): void
    {
        $container = $this->buildContainer(withOrm: false);

        self::assertSame([['channel' => 'fuzzphony']], $container->getDefinition('fuzzphony.metrics')->getTag('monolog.logger'));
    }

    public function testTheEngineTheWorkerCommandAndTheRefreshHandlerReceiveTheMetricsService(): void
    {
        $container = $this->buildContainer(withOrm: false);

        self::assertEquals(new Reference('fuzzphony.metrics'), $container->getDefinition('fuzzphony.engine')->getArgument(3));
        self::assertEquals(new Reference('fuzzphony.metrics'), $container->getDefinition(WorkerCommand::class)->getArgument(3));
        self::assertEquals(new Reference('fuzzphony.metrics'), $container->getDefinition('fuzzphony.messenger.refresh_handler')->getArgument(1));
    }

    /**
     * AbstractBundle::getPath() assumes the modern layout (bundle class in <root>/src/, templates in <root>/templates/),
     * but this package keeps the class in src/Bundle/ next to its templates/, so FuzzphonyBundle overrides getPath() to
     * return __DIR__; otherwise TwigBundle never registers the "@Fuzzphony" namespace and <twig:Fuzzphony:Search />
     * dies with 'There are no registered paths for namespace "Fuzzphony"'.
     */
    public function testTemplatesAreWhereTwigBundleLooksForThem(): void
    {
        $template = (new FuzzphonyBundle())->getPath() . '/templates/components/Search.html.twig';

        self::assertFileExists($template);
    }

    public function testEveryCommandIsRegisteredAsAConsoleCommand(): void
    {
        $container = $this->buildContainer(withOrm: false);

        self::assertSame(
            [SchemaCommand::class, DoctorCommand::class, ReindexCommand::class, VocabularyPruneCommand::class, WorkerCommand::class, SearchCommand::class, WizardCommand::class],
            array_keys($container->findTaggedServiceIds('console.command')),
        );
    }

    public function testTheSchemaFilterIsPrependedForTheFuzzphonyConnection(): void
    {
        $public = $this->prepended(['connection' => 'default'], null);
        $dedicated = $this->prepended(['connection' => 'main', 'schema' => 'fuzzphony'], ['dbal' => ['url' => 'pgsql://x']]);

        self::assertSame([['dbal' => ['connections' => ['default' => ['schema_filter' => '~^(?!(public\.)?fuzzphony_)~']]]]], $public->getExtensionConfig('doctrine'));
        self::assertSame(['dbal' => ['connections' => ['main' => ['schema_filter' => '~^(?!fuzzphony\.)~']]]], $dedicated->getExtensionConfig('doctrine')[0]);
        self::assertFalse($dedicated->hasParameter('fuzzphony.app_schema_filter'));
    }

    public function testPrependRecordsTheDbalConnectionNamesForTheConnectionsCheck(): void
    {
        $named = $this->prepended([], ['dbal' => ['connections' => ['main' => [], 'reports' => []], 'default_connection' => 'main']]);
        $single = $this->prepended([], ['dbal' => ['url' => 'pgsql://x']]);
        $none = $this->prepended([], ['orm' => []]);

        self::assertSame(['main', 'reports'], $named->getParameter('fuzzphony.dbal_connections'));
        self::assertSame(['default'], $single->getParameter('fuzzphony.dbal_connections'));
        self::assertFalse($none->hasParameter('fuzzphony.dbal_connections'), 'no dbal key: nothing is known, nothing is checked');
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function ownFilters(): iterable
    {
        yield 'shorthand dbal config' => [['dbal' => ['schema_filter' => '~^(?!legacy_)~']]];
        yield 'named connection' => [['dbal' => ['connections' => ['default' => ['schema_filter' => '~^(?!legacy_)~']]]]];
        yield 'the named connection wins' => [['dbal' => ['schema_filter' => '~^(?!other_)~', 'connections' => ['default' => ['schema_filter' => '~^(?!legacy_)~']]]]];
    }

    /** @param array<string, mixed> $doctrine */
    #[DataProvider('ownFilters')]
    public function testAnApplicationFilterIsLeftAloneAndHandedToTheDoctor(array $doctrine): void
    {
        $container = $this->prepended(['schema' => 'fuzzphony'], $doctrine);

        self::assertSame([$doctrine], $container->getExtensionConfig('doctrine'), 'nothing prepended');
        self::assertSame('~^(?!legacy_)~', $container->getParameter('fuzzphony.app_schema_filter'));

        $extension = $container->getExtension('fuzzphony');
        $extension->load(array_values(array_filter($container->getExtensionConfig('fuzzphony'), 'is_array')), $container);
        self::assertSame(['~^(?!legacy_)~', 'fuzzphony', false], array_slice($container->getDefinition(DoctorCommand::class)->getArguments(), 1, 3));
    }

    public function testAnotherConnectionsFilterDoesNotCount(): void
    {
        $container = $this->prepended([], ['dbal' => ['connections' => ['legacy' => ['schema_filter' => '~^(?!legacy_)~']]]]);

        self::assertFalse($container->hasParameter('fuzzphony.app_schema_filter'));
        self::assertSame(['dbal' => ['connections' => ['default' => ['schema_filter' => '~^(?!(public\.)?fuzzphony_)~']]]], $container->getExtensionConfig('doctrine')[0]);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function parameterisedSettings(): iterable
    {
        yield 'env connection' => [['connection' => '%env(FUZZPHONY_CONNECTION)%']];
        yield 'env schema' => [['schema' => '%env(FUZZPHONY_SCHEMA)%']];
        yield 'parameter schema' => [['schema' => '%fuzzphony_schema%']];
    }

    /** @param array<string, mixed> $fuzzphony */
    #[DataProvider('parameterisedSettings')]
    public function testAParameterisedConnectionOrSchemaSkipsThePrepend(array $fuzzphony): void
    {
        $container = $this->prepended($fuzzphony, ['dbal' => ['schema_filter' => '~^(?!legacy_)~']]);

        self::assertSame([['dbal' => ['schema_filter' => '~^(?!legacy_)~']]], $container->getExtensionConfig('doctrine'), 'nothing prepended');
        self::assertFalse($container->hasParameter('fuzzphony.app_schema_filter'), 'and nothing for the doctor to check');
    }

    public function testThePrependPhaseRemembersTheOrmForTheLoadPhase(): void
    {
        // loadExtension() runs on a temporary builder without extensions; only this parameter tells it that the ORM is configured
        $orm = ['orm' => ['auto_mapping' => true]];
        self::assertTrue($this->prepended([], $orm)->getParameter('fuzzphony.doctrine_orm'));
        self::assertTrue($this->prepended(['connection' => '%env(DB)%'], $orm)->getParameter('fuzzphony.doctrine_orm'));
        // DoctrineBundle without `orm:` has no entity manager service to wire to
        self::assertFalse($this->prepended([], null)->getParameter('fuzzphony.doctrine_orm'));
        self::assertFalse($this->prepended([], ['dbal' => ['url' => 'x']])->getParameter('fuzzphony.doctrine_orm'));
        self::assertFalse($this->prepended([], null, withDoctrine: false)->hasParameter('fuzzphony.doctrine_orm'));
    }

    public function testWithoutDoctrineNothingIsPrepended(): void
    {
        $container = $this->prepended([], null, withDoctrine: false);

        self::assertSame([], $container->getExtensionConfig('doctrine'));
        self::assertFalse($container->hasParameter('fuzzphony.app_schema_filter'));
        $container->getExtension('fuzzphony')->load(array_values(array_filter($container->getExtensionConfig('fuzzphony'), 'is_array')), $container);
        self::assertSame([null, 'public', false], array_slice($container->getDefinition(DoctorCommand::class)->getArguments(), 1, 3));
    }

    public function testTheDefaultsOfTheConfigurationTree(): void
    {
        $container = $this->buildContainer(withOrm: false, config: ['orm_sync' => ['async' => true]]);

        self::assertEquals(
            [new Reference('fuzzphony'), 500, 1.0, new Reference('fuzzphony.metrics')],
            $container->getDefinition(WorkerCommand::class)->getArguments(),
        );
        self::assertEquals(
            [new Reference('messenger.default_bus'), 500],
            $container->getDefinition('fuzzphony.refresh_dispatcher')->getArguments(),
        );
    }

    public function testExplicitSettingsReachTheServices(): void
    {
        $container = $this->buildContainer(withOrm: true, config: [
            'connection' => 'main',
            'worker' => ['batch_size' => 250, 'idle_sleep' => 0.5],
            'orm_sync' => ['async' => true, 'chunk_size' => 25],
            'indexes' => ['products' => ['sync' => 'manual']],
        ]);

        self::assertEquals(new Reference('doctrine.dbal.main_connection'), $container->getDefinition('fuzzphony.connection')->getArgument(0));
        self::assertEquals([new Reference('fuzzphony'), 250, 0.5, new Reference('fuzzphony.metrics')], $container->getDefinition(WorkerCommand::class)->getArguments());
        self::assertEquals([new Reference('messenger.default_bus'), 25], $container->getDefinition('fuzzphony.refresh_dispatcher')->getArguments());
        self::assertSame(['products' => ['sync' => 'manual']], $container->getDefinition('fuzzphony.registry')->getArgument(0));
        self::assertSame(
            ['main', 'main', 'main', 'main'],
            array_column($container->getDefinition('fuzzphony.orm_sync_listener')->getTag('doctrine.event_listener'), 'connection'),
        );
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function settingBoundaries(): iterable
    {
        yield 'batch_size 1' => [['worker' => ['batch_size' => 1]], true];
        yield 'batch_size 0' => [['worker' => ['batch_size' => 0]], false];
        yield 'idle_sleep 0.05' => [['worker' => ['idle_sleep' => 0.05]], true];
        yield 'idle_sleep 0.04' => [['worker' => ['idle_sleep' => 0.04]], false];
        yield 'chunk_size 1' => [['orm_sync' => ['chunk_size' => 1]], true];
        yield 'chunk_size 0' => [['orm_sync' => ['chunk_size' => 0]], false];
    }

    /** @param array<string, mixed> $config */
    #[DataProvider('settingBoundaries')]
    public function testTheMinimumsOfTheNumericSettings(array $config, bool $accepted): void
    {
        if (!$accepted) {
            $this->expectException(InvalidConfigurationException::class);
        }

        $container = $this->buildContainer(withOrm: false, config: $config);

        self::assertTrue($container->hasDefinition('fuzzphony'));
    }

    /** @return iterable<string, array{string}> */
    public static function aliases(): iterable
    {
        yield 'Connection' => [\Fuzzphony\Core\Database\Connection::class];
        yield 'MetricsCollector' => [MetricsCollector::class];
        yield 'Engine' => [Engine::class];
        yield 'EntityLoader' => [EntityLoader::class];
        yield 'IndexRegistry' => [IndexRegistry::class];
        yield 'Fuzzphony' => [Fuzzphony::class];
        yield 'SourceIntrospector' => [\Fuzzphony\Core\Wizard\SourceIntrospector::class];
        yield 'RefreshDispatcher' => [\Fuzzphony\Core\Sync\RefreshDispatcher::class];
    }

    #[DataProvider('aliases')]
    public function testEveryInterfaceIsAliasedToItsService(string $interface): void
    {
        $container = $this->buildContainer(withOrm: true);

        self::assertTrue($container->hasAlias($interface));
    }

    public function testServicesAreNeitherAutowiredNorAutoconfiguredUnlessSaid(): void
    {
        $container = $this->buildContainer(withOrm: true);

        foreach (['fuzzphony.connection', 'fuzzphony.engine', 'fuzzphony.registry', 'fuzzphony', 'fuzzphony.discovery', WorkerCommand::class] as $id) {
            self::assertFalse($container->getDefinition($id)->isAutowired(), $id . ' autowired');
            self::assertFalse($container->getDefinition($id)->isAutoconfigured(), $id . ' autoconfigured');
        }
        self::assertTrue($container->getDefinition(FuzzphonySearchFilter::class)->isAutowired());
        self::assertFalse($container->getDefinition(FuzzphonySearchFilter::class)->isAutoconfigured());
        self::assertTrue($container->getDefinition(SearchComponent::class)->isAutoconfigured());
        self::assertFalse($container->getDefinition(SearchComponent::class)->isAutowired());
    }

    public function testEveryServiceReceivesItsCollaborators(): void
    {
        $container = $this->buildContainer(withOrm: true);
        $fuzzphony = new Reference('fuzzphony');
        $connection = new Reference('fuzzphony.connection');

        self::assertEquals([new Reference('doctrine.orm.entity_manager')], $container->getDefinition('fuzzphony.discovery')->getArguments());
        self::assertEquals([new Reference('doctrine.orm.entity_manager'), $fuzzphony], $container->getDefinition('fuzzphony.entity_loader')->getArguments());
        self::assertEquals([new Reference('fuzzphony.engine')], $container->getDefinition('fuzzphony.refresh_dispatcher')->getArguments());
        self::assertEquals([$fuzzphony, 'q', 'default', 500, new Reference('fuzzphony.actor_resolver')], $container->getDefinition(FuzzphonySearchFilter::class)->getArguments());
        self::assertEquals([$fuzzphony, new Reference('fuzzphony.actor_resolver')], $container->getDefinition(SearchComponent::class)->getArguments());
        self::assertEquals([new Reference('fuzzphony.refresh_dispatcher'), new Reference('fuzzphony.registry')], $container->getDefinition('fuzzphony.orm_sync_listener')->getArguments());
        self::assertEquals([$fuzzphony, $connection], array_slice($container->getDefinition(SchemaCommand::class)->getArguments(), 0, 2));
        self::assertEquals([$fuzzphony, new Reference('fuzzphony.metrics')], $container->getDefinition(ReindexCommand::class)->getArguments());
        self::assertEquals([new Reference('fuzzphony.operator')], $container->getDefinition(SearchCommand::class)->getArguments());
        self::assertEquals(
            [new Reference('fuzzphony.introspector'), new Reference('fuzzphony.engine'), $connection],
            $container->getDefinition(WizardCommand::class)->getArguments(),
        );
    }

    public function testTheOrmSyncListenerListensToEveryLifecycleEventOfTheConnection(): void
    {
        $container = $this->buildContainer(withOrm: true);

        self::assertSame(
            [
                ['event' => 'postPersist', 'connection' => 'default'],
                ['event' => 'postUpdate', 'connection' => 'default'],
                ['event' => 'preRemove', 'connection' => 'default'],
                ['event' => 'postFlush', 'connection' => 'default'],
            ],
            $container->getDefinition('fuzzphony.orm_sync_listener')->getTag('doctrine.event_listener'),
        );
    }

    /** loadExtension() is public and takes a plain array: a configuration without the tree's defaults still yields the documented ones. */
    public function testAnIncompleteConfigurationFallsBackToTheDocumentedDefaults(): void
    {
        $container = $this->buildContainer(withOrm: true, config: [], direct: true);

        self::assertEquals(new Reference('doctrine.dbal.default_connection'), $container->getDefinition('fuzzphony.connection')->getArgument(0));
        self::assertEquals(new Reference('fuzzphony.discovery'), $container->getDefinition('fuzzphony.registry')->getArgument(1), 'entities are discovered');
        self::assertSame([], $container->getDefinition('fuzzphony.registry')->getArgument(0));
        self::assertSame(ImmediateRefreshDispatcher::class, $container->getDefinition('fuzzphony.refresh_dispatcher')->getClass(), 'synchronous');
        self::assertEquals([new Reference('fuzzphony'), 500, 1.0, new Reference('fuzzphony.metrics')], $container->getDefinition(WorkerCommand::class)->getArguments());

        $async = $this->buildContainer(withOrm: false, config: ['orm_sync' => ['async' => true]], direct: true);
        self::assertEquals([new Reference('messenger.default_bus'), 500], $async->getDefinition('fuzzphony.refresh_dispatcher')->getArguments());
    }

    public function testBlankNamesInAnIncompleteConfigurationFallBackToTheDefaults(): void
    {
        $container = $this->buildContainer(withOrm: false, config: ['connection' => '', 'extension_schema' => '', 'schema' => ''], direct: true);

        self::assertEquals(new Reference('doctrine.dbal.default_connection'), $container->getDefinition('fuzzphony.connection')->getArgument(0));
        self::assertSame('public', $container->getDefinition('fuzzphony.engine')->getArgument(1));
        self::assertSame('public', $container->getDefinition('fuzzphony.engine')->getArgument(2));
    }

    /**
     * Registers Fuzzphony's extension (and a fake "doctrine" one), loads the given configs and
     * runs the prepend phase, as a kernel does before loading the extensions.
     *
     * @param array<string, mixed>      $fuzzphony
     * @param array<string, mixed>|null $doctrine
     */
    private function prepended(array $fuzzphony, ?array $doctrine, bool $withDoctrine = true): ContainerBuilder
    {
        $container = new ContainerBuilder();
        foreach (['kernel.environment' => 'test', 'kernel.debug' => false, 'kernel.project_dir' => dirname(__DIR__, 3), 'kernel.cache_dir' => sys_get_temp_dir(), 'kernel.build_dir' => sys_get_temp_dir()] as $name => $value) {
            $container->setParameter($name, $value);
        }
        if ($withDoctrine) {
            $container->registerExtension(new class extends Extension {
                #[\Override]
                public function load(array $configs, ContainerBuilder $container): void {}

                #[\Override]
                public function getAlias(): string
                {
                    return 'doctrine';
                }
            });
        }
        $extension = (new FuzzphonyBundle())->getContainerExtension();
        self::assertInstanceOf(PrependExtensionInterface::class, $extension);
        $container->registerExtension($extension);
        $container->loadFromExtension('fuzzphony', $fuzzphony);
        if ($doctrine !== null) {
            $container->loadFromExtension('doctrine', $doctrine);
        }
        $extension->prepend($container);

        return $container;
    }

    /** @param array<string, mixed> $config */
    private function buildContainer(bool $withOrm, array $config = [], bool $direct = false, bool $debug = false, ?bool $registryCacheInCli = null): ContainerBuilder
    {
        $container = new ContainerBuilder();
        if ($registryCacheInCli !== null) {
            $container->setParameter('fuzzphony.registry_cache_in_cli', $registryCacheInCli);
        }
        // Older AbstractBundle/BundleExtension versions read these while loading; a real kernel always sets them.
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.debug', $debug);
        $container->setParameter('kernel.project_dir', dirname(__DIR__, 3));
        $container->setParameter('kernel.cache_dir', sys_get_temp_dir());
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        if ($withOrm) {
            $container->registerExtension(new class extends Extension {
                #[\Override]
                public function load(array $configs, ContainerBuilder $container): void {}

                #[\Override]
                public function getAlias(): string
                {
                    return 'doctrine';
                }
            });
        }

        $container->register('doctrine.dbal.default_connection', DbalConnection::class)->setSynthetic(true)->setPublic(true);
        // A real kernel always provides this; fuzzphony.metrics falls back to it when promphp/apcu aren't both available.
        $container->register('logger', \Psr\Log\LoggerInterface::class)->setSynthetic(true)->setPublic(true);
        if ($withOrm) {
            $container->register('doctrine.orm.entity_manager', EntityManagerInterface::class)->setSynthetic(true)->setPublic(true);
        }

        $bundle = new FuzzphonyBundle();
        $extension = $bundle->getContainerExtension();
        self::assertNotNull($extension);
        $container->registerExtension($extension);
        if ($direct) {
            $instanceof = [];
            $bundle->loadExtension($config, new ContainerConfigurator($container, new PhpFileLoader($container, new FileLocator()), $instanceof, __FILE__, __FILE__), $container);

            return $container;
        }
        $extension->load([$config], $container);

        return $container;
    }
}
