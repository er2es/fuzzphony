<?php

declare(strict_types=1);

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait {
        configureContainer as private configureBaseContainer;
    }

    /**
     * The one opt-in flag of the record-linkage part of the demo (DEMO_LINKAGE, on unless it is `0`). It decides at container build time:
     * config/linkage/ (the lk_* indexes and the link profiles) is loaded or not, the parameter `app.linkage` and the Twig global
     * `linkage_enabled` follow it, and the container of a stack without linkage has its own cache directory (the image bakes both).
     */
    public static function linkageEnabled(): bool
    {
        $flag = $_SERVER['DEMO_LINKAGE'] ?? $_ENV['DEMO_LINKAGE'] ?? getenv('DEMO_LINKAGE');

        return $flag === false || trim((string) $flag) !== '0';
    }

    #[\Override]
    public function getCacheDir(): string
    {
        return parent::getCacheDir() . (self::linkageEnabled() ? '' : '_nolinkage');
    }

    private function configureContainer(ContainerConfigurator $container, LoaderInterface $loader, ContainerBuilder $builder): void
    {
        $this->configureBaseContainer($container, $loader, $builder);
        $builder->setParameter('app.linkage', self::linkageEnabled());
        if (self::linkageEnabled()) {
            $container->import($this->getProjectDir() . '/config/linkage/*.yaml');
        }
    }
}
