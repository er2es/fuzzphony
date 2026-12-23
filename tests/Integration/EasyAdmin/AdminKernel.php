<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\EasyAdmin;

use Composer\InstalledVersions;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use EasyCorp\Bundle\EasyAdminBundle\EasyAdminBundle;
use Fuzzphony\Bundle\FuzzphonyBundle;
use Fuzzphony\Core\Observability\LoggingMetricsCollector;
use Fuzzphony\Tests\Fixtures\EasyAdmin\ApplicationListener;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Controller\ShopController;
use Fuzzphony\Tests\Fixtures\EasyAdmin\Ids\BadgeNumberType;
use Fuzzphony\Tests\Fixtures\EasyAdmin\ItemVoter;
use Fuzzphony\Tests\Fixtures\EasyAdmin\MigrateCommand;
use Fuzzphony\Tests\Fixtures\EasyAdmin\NotDeletedFilter;
use Fuzzphony\Tests\Integration\Bridge\DoctrineTestCase;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use Fuzzphony\Tests\Support\RecordingLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\UX\TwigComponent\TwigComponentBundle;
use Twig\Extra\TwigExtraBundle\TwigExtraBundle;

/**
 * A production kernel with the real EasyAdmin: the controllers of tests/Fixtures/EasyAdmin, and the users `boss` (ROLE_BOSS)
 * and `clerk`. The compiled container is kept between runs, in a directory of its own for every database, set of packages,
 * configuration and state of the source.
 *
 * @internal
 */
final class AdminKernel extends Kernel
{
    use MicroKernelTrait;

    /** The environment with a database user for each task (docs/roles.md), on the connections `default`, `worker` and `admin`. */
    public const string ROLES = 'roles';

    private const string FIXTURES = __DIR__ . '/../../Fixtures/EasyAdmin';

    private static ?string $source = null;
    private readonly string $scratch;

    /** @param array<string, mixed> $fuzzphony the configuration of the bundle; without `easyadmin` the bridge is off */
    public function __construct(private readonly array $fuzzphony, string $environment = 'prod')
    {
        parent::__construct($environment, false);
        $own = sys_get_temp_dir() . '/fuzzphony-easyadmin/' . hash('xxh128', serialize([PostgresTestCase::dsn(), $environment, $fuzzphony]));
        $this->scratch = $own . '/' . hash('xxh128', self::source());
        if (!is_dir($this->scratch)) {
            new Filesystem()->remove($own); // made with other packages or from an older source
        }
    }

    /** The database user of a role; the admin is the user of the tests. */
    public static function role(string $role): string
    {
        return PostgresTestCase::role('ea_' . $role);
    }

    /** What a container is made of: the packages, and the state of the source (nothing else notices a change outside debug mode). */
    private static function source(): string
    {
        if (self::$source === null) {
            $bundle = dirname((string) new \ReflectionClass(FuzzphonyBundle::class)->getFileName(), 2);
            $newest = (int) filemtime(__FILE__);
            foreach ([$bundle, self::FIXTURES] as $directory) {
                /** @var \SplFileInfo $file */
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                    $newest = max($newest, $file->getMTime());
                }
            }
            self::$source = serialize([InstalledVersions::getAllRawData(), $bundle, $newest]);
        }

        return self::$source;
    }

    #[\Override]
    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new SecurityBundle();
        yield new TwigBundle();
        yield new TwigExtraBundle();
        yield new TwigComponentBundle();
        yield new DoctrineBundle();
        yield new EasyAdminBundle();
        yield new FuzzphonyBundle();
    }

    #[\Override]
    public function getProjectDir(): string
    {
        return $this->scratch;
    }

    #[\Override]
    public function getCacheDir(): string
    {
        return $this->scratch . '/cache';
    }

    #[\Override]
    public function getBuildDir(): string
    {
        return $this->getCacheDir();
    }

    #[\Override]
    public function getLogDir(): string
    {
        return $this->scratch . '/log';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->parameters()->set('.container.dumper.inline_factories', true); // one file instead of a file per service
        $container->extension('framework', [
            'secret' => 'fuzzphony-easyadmin',
            'test' => true,
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => false],
            'router' => ['utf8' => true],
            'csrf_protection' => true,
            'session' => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            'assets' => [],
            'rate_limiter' => ['one_an_hour' => ['policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 hour']],
        ]);
        $container->extension('security', [
            'password_hashers' => [PasswordAuthenticatedUserInterface::class => 'plaintext'],
            'providers' => ['staff' => ['memory' => ['users' => [
                'boss' => ['password' => 'x', 'roles' => ['ROLE_BOSS']],
                'clerk' => ['password' => 'x', 'roles' => ['ROLE_USER']],
            ]]]],
            'firewalls' => ['main' => ['provider' => 'staff', 'http_basic' => [], 'logout' => ['path' => '/logout']]],
        ]);
        $container->extension('twig_component', ['anonymous_template_directory' => 'components/', 'defaults' => []]);
        $database = DoctrineTestCase::dbalParams(PostgresTestCase::dsn()) + [
            'server_version' => '15.0',
            'mapping_types' => ['_text' => 'string'], // doctrine:schema:update reads every table, those another test class has left too
        ];
        $connections = ['default' => $database, 'remote' => $database];
        if ($this->environment === self::ROLES) {
            $connections += ['admin' => $database, 'worker' => ['user' => self::role('worker')] + $database];
            $connections['default'] = ['user' => self::role('search')] + $database;
        }
        $mapping = static fn(string $directory): array => ['type' => 'attribute', 'dir' => self::FIXTURES . '/' . $directory, 'prefix' => 'Fuzzphony\\Tests\\Fixtures\\EasyAdmin\\' . $directory, 'is_bundle' => false];
        // DoctrineBundle 2 with ORM 3 needs this option, DoctrineBundle 3 has no longer got it
        $mode = version_compare((string) InstalledVersions::getVersion('doctrine/doctrine-bundle'), '3', '<') ? ['report_fields_where_declared' => true] : [];
        $container->extension('doctrine', [
            'dbal' => ['default_connection' => 'default', 'types' => ['badge_number' => BadgeNumberType::class], 'connections' => $connections],
            'orm' => ['default_entity_manager' => 'default', 'entity_managers' => [
                'default' => $mode + [
                    'connection' => 'default',
                    'naming_strategy' => 'doctrine.orm.naming_strategy.underscore_number_aware',
                    'mappings' => ['Entity' => $mapping('Entity'), 'Ids' => $mapping('Ids')],
                    'filters' => ['not_deleted' => ['class' => NotDeletedFilter::class, 'enabled' => false]],
                ],
                'remote' => $mode + ['connection' => 'remote', 'mappings' => ['Remote' => $mapping('Remote')]],
            ]],
        ]);
        $container->extension('fuzzphony', $this->fuzzphony);

        $services = $container->services()->defaults()->autowire()->autoconfigure();
        $services->load('Fuzzphony\\Tests\\Fixtures\\EasyAdmin\\Controller\\', self::FIXTURES . '/Controller/')->tag('controller.service_arguments');
        $services->set(ApplicationListener::class);
        $services->set(ItemVoter::class);
        $services->set(MigrateCommand::class);
        $services->set('logger', RecordingLogger::class)->public();
        $services->set('fuzzphony.metrics', LoggingMetricsCollector::class); // the counters are lines of the log
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('.', 'easyadmin.routes');
        $routes->add('shop', '/shop')->controller(ShopController::class);
    }
}
