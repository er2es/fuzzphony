<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle;

use EasyCorp\Bundle\EasyAdminBundle\EasyAdminBundle;
use Fuzzphony\Bundle\Command\EasyAdminCommand;
use Fuzzphony\Bundle\FuzzphonyBundle;
use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Voucher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/** `fuzzphony.easyadmin`: what it registers, and which configuration it refuses. */
final class FuzzphonyBundleEasyAdminTest extends TestCase
{
    use BuildsBundleContainer;

    /** @param array<string, mixed> $config */
    #[TestWith([[]])]
    #[TestWith([['easyadmin' => false]])]
    #[TestWith([['easyadmin' => ['enabled' => false, 'language' => 'english']]])]
    public function testOnlyTheCommandThatCleansUpIsThereUnlessItIsSwitchedOn(array $config): void
    {
        $container = $this->load($config);

        self::assertSame([EasyAdminCommand::class], self::services($container));
        self::assertFalse($container->getDefinition(EasyAdminCommand::class)->getArgument(4));
    }

    /** The package may be there for another application of the repository, or without Doctrine: then there is nothing to clean up. */
    public function testAnApplicationWithoutTheBundleOfEasyAdminGetsNoCommand(): void
    {
        self::assertSame([], self::services($this->load([], bundles: [])));
    }

    /** @return iterable<string, array{mixed, string, list<string>, 3?: int|null}> the option, the environment, the ways to an index, rows after a migration */
    public static function setups(): iterable
    {
        yield 'auto, developing' => [true, 'dev', ['setup_after_migration', 'setup_after_search'], 100_000];
        yield 'auto, on a server' => [true, 'prod', ['setup_after_migration'], 100_000];
        yield 'auto, with other options' => [['language' => 'english'], 'prod', ['setup_after_migration'], 100_000];
        yield 'migrations' => [['setup' => 'migrations'], 'dev', ['setup_after_migration'], null];
        yield 'manual' => [['setup' => 'manual'], 'dev', []];
    }

    /** @param list<string> $ways */
    #[DataProvider('setups')]
    public function testTheSetupDecidesWhenAnIndexIsMade(mixed $option, string $environment, array $ways, ?int $rows = null): void
    {
        $container = $this->load(['easyadmin' => $option], $environment);

        self::assertSame([], array_diff([EasyAdminCommand::class, 'fuzzphony.easyadmin.paginator', 'fuzzphony.easyadmin.search_listener'], self::services($container)));
        self::assertSame($ways, array_values(array_filter(['setup_after_migration', 'setup_after_search'], static fn(string $way): bool => $container->hasDefinition('fuzzphony.easyadmin.' . $way))));
        if ($ways !== []) {
            self::assertSame($rows, $container->getDefinition('fuzzphony.easyadmin.setup_after_migration')->getArgument(1));
        }
    }

    public function testItsWarningsAreInTheLogOfFuzzphony(): void
    {
        $container = $this->load(['easyadmin' => true], 'dev');
        foreach (['search_listener', 'setup_after_search'] as $service) {
            self::assertSame([['channel' => 'fuzzphony']], $container->getDefinition('fuzzphony.easyadmin.' . $service)->getTag('monolog.logger'), $service);
        }
    }

    /** A leading backslash is no other class. */
    public function testAnEntityIsExcludedByItsClass(): void
    {
        $indexes = $this->load(['easyadmin' => ['exclude' => ['\\' . Voucher::class]]])->getDefinition('fuzzphony.easyadmin.indexes');

        self::assertContains([Voucher::class], $indexes->getArguments());
    }

    public function testAnUnknownExcludedClassIsRefused(): void
    {
        $this->expectExceptionObject(new InvalidConfiguration('fuzzphony.easyadmin.exclude names the class "App\Entity\Vuocher", which does not exist.'));
        $this->load(['easyadmin' => ['exclude' => ['App\Entity\Vuocher']]]);
    }

    public function testAnUnknownSetupIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"fuzzphony.easyadmin.setup"');
        $this->load(['easyadmin' => ['setup' => 'sometimes']]);
    }

    public function testItNeedsTheOrm(): void
    {
        $this->expectExceptionObject(new InvalidConfiguration('fuzzphony.easyadmin needs EasyAdmin and Doctrine ORM: composer require easycorp/easyadmin-bundle'));
        $this->load(['easyadmin' => true], orm: false);
    }

    public function testItNeedsEasyAdmin(): void
    {
        FuzzphonyBundle::assertEasyAdminPackage(true);
        $this->expectException(InvalidConfiguration::class);
        FuzzphonyBundle::assertEasyAdminPackage(false);
    }

    /**
     * @param array<string, mixed>        $config
     * @param array<string, class-string> $bundles
     */
    private function load(array $config, string $environment = 'prod', bool $orm = true, array $bundles = ['EasyAdminBundle' => EasyAdminBundle::class]): ContainerBuilder
    {
        $container = $this->kernelContainer();
        $container->setParameter('kernel.environment', $environment);
        $container->setParameter('fuzzphony.doctrine_orm', $orm);
        $container->setParameter('kernel.bundles', $bundles);
        $extension = new FuzzphonyBundle()->getContainerExtension();
        self::assertNotNull($extension);
        $extension->load([$config], $container);

        return $container;
    }

    /** @return list<string> */
    private static function services(ContainerBuilder $container): array
    {
        return array_values(array_filter($container->getServiceIds(), static fn(string $id): bool => $id === EasyAdminCommand::class || str_starts_with($id, 'fuzzphony.easyadmin.')));
    }
}
