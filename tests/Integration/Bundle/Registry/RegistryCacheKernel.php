<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\Bundle\Registry;

use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Fuzzphony\Bundle\FuzzphonyBundle;
use Fuzzphony\Tests\Integration\Bridge\DoctrineTestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

/**
 * A real Symfony kernel (FrameworkBundle + FuzzphonyBundle) with a real, compiled container and a real cache.system,
 * whose "doctrine.orm.entity_manager" is a real EntityManager that counts how often the entity metadata is enumerated
 * (what the #[Searchable] discovery does). DoctrineBundle itself is not installed, so a stub extension registered
 * under the alias "doctrine" makes FuzzphonyBundle switch its ORM wiring on.
 *
 * @internal
 */
final class RegistryCacheKernel extends Kernel
{
    use MicroKernelTrait;

    /** How many times the metadata of all entities was enumerated (by any kernel of this process). */
    public static int $metadataEnumerations = 0;

    /**
     * @param bool               $cacheInCli         the test seam of RegistryFactory: the registry cache applies to web requests only, and this suite runs in the command line
     * @param array<string, mixed> $fuzzphony        the bundle's own configuration (indexes ...), none by default
     * @param list<class-string> $definitionClasses classes with #[AsIndexDefinition] registered as autoconfigured services
     */
    public function __construct(private readonly string $cacheDir, bool $debug, private readonly bool $cacheInCli = true, private readonly array $fuzzphony = [], private readonly array $definitionClasses = [])
    {
        parent::__construct('prod', $debug);
    }

    #[\Override]
    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineStubBundle();
        yield new FuzzphonyBundle();
    }

    #[\Override]
    public function getProjectDir(): string
    {
        return __DIR__;
    }

    #[\Override]
    public function getCacheDir(): string
    {
        return $this->cacheDir . '/cache';
    }

    #[\Override]
    public function getBuildDir(): string
    {
        return $this->getCacheDir();
    }

    #[\Override]
    public function getLogDir(): string
    {
        return $this->cacheDir . '/log';
    }

    public static function entityManager(): EntityManagerInterface
    {
        $config = DoctrineTestCase::attributeConfig([__DIR__ . '/../../../Fixtures/Doctrine']);
        $config->setClassMetadataFactoryName(CountingMetadataFactory::class);

        return new EntityManager(DoctrineTestCase::dbalConnection(), $config);
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->parameters()->set('fuzzphony.registry_cache_in_cli', $this->cacheInCli);
        $container->extension('framework', [
            'secret' => 'fuzzphony-test',
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => false],
        ]);

        if ($this->fuzzphony !== []) {
            $container->extension('fuzzphony', $this->fuzzphony);
        }

        // the bundle wires the ORM only when `orm:` is configured (the real DoctrineBundle's config tree is not loaded here: any array will do)
        $container->extension('doctrine', ['orm' => ['auto_mapping' => true]]);

        $services = $container->services();
        $services->set('doctrine.dbal.default_connection', DbalConnection::class)->factory([DoctrineTestCase::class, 'dbalConnection']);
        $services->set('doctrine.orm.entity_manager', EntityManagerInterface::class)->factory([self::class, 'entityManager']);
        $services->set('logger', NullLogger::class);
        foreach ($this->definitionClasses as $class) {
            $services->set($class)->autoconfigure();
        }
        // private services are inlined/removed from a compiled container: reach the two under test through public aliases
        $services->alias('test.registry', 'fuzzphony.registry')->public();
        $services->alias('test.cache', 'cache.system')->public();
        if (!$this->debug) {
            $services->alias('test.warmer', 'fuzzphony.registry_cache_warmer')->public();
        }
    }
}
