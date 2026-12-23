<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\EasyAdmin;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Fuzzphony\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Assert;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Console\Tester\ApplicationTester;

/** The running application of a test: its pages as a user sees them, its console and its log. */
final readonly class AdminApp
{
    private AdminKernel $kernel;

    /** @param array<string, mixed> $fuzzphony the configuration of the bundle; without `easyadmin` the bridge is off */
    public function __construct(private array $fuzzphony, private string $environment = 'prod')
    {
        $this->kernel = new AdminKernel($fuzzphony, $environment);
        $this->kernel->boot();
    }

    public function close(): void
    {
        $this->kernel->shutdown();
    }

    /** @param array<string, mixed> $parameters more of the URL: filters, sort, page ... */
    public function search(string $list, string $typed, array $parameters = [], string $user = 'boss'): Listing
    {
        return $this->list($list, ['query' => $typed] + $parameters, $user);
    }

    /** @param array<string, mixed> $parameters */
    public function list(string $list, array $parameters = [], string $user = 'boss'): Listing
    {
        $browser = $this->browser($user);
        $page = $browser->request('GET', $list, $parameters);

        return Listing::read($browser->getResponse()->getStatusCode(), $page);
    }

    public function browser(string $user = 'boss'): KernelBrowser
    {
        $browser = new KernelBrowser($this->kernel, ['PHP_AUTH_USER' => $user, 'PHP_AUTH_PW' => 'x']);
        $browser->disableReboot();

        return $browser;
    }

    /**
     * Runs a command like bin/console does: in an application of its own, so the next page finds nothing in memory.
     *
     * @param array<string, mixed> $input
     */
    public function console(string $command, array $input = [], int $exitCode = 0): string
    {
        $kernel = new AdminKernel($this->fuzzphony, $this->environment);
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $console = new ApplicationTester($application);
        $exit = $console->run(['command' => $command] + $input, ['interactive' => false, 'decorated' => false, 'capture_stderr_separately' => false]);
        $kernel->shutdown();
        Assert::assertSame($exitCode, $exit, $command . ': ' . $console->getDisplay());

        return $console->getDisplay(true);
    }

    /**
     * What `fuzzphony:easyadmin --format=json` says about an entity.
     *
     * @param class-string $entity
     *
     * @return array{entity: string, controllers: list<string>, index: string|null, fields: list<string>, state: string, waiting: int}
     */
    public function state(string $entity): array
    {
        /** @var array{lists: list<array{entity: string, controllers: list<string>, index: string|null, fields: list<string>, state: string, waiting: int}>} $answer */
        $answer = json_decode($this->console('fuzzphony:easyadmin', ['--format' => 'json']), true, flags: \JSON_THROW_ON_ERROR);

        return array_column($answer['lists'], null, 'entity')[$entity];
    }

    public function entityManager(string $name = 'default'): EntityManagerInterface
    {
        $doctrine = $this->kernel->getContainer()->get('doctrine');
        Assert::assertInstanceOf(ManagerRegistry::class, $doctrine);
        $em = $doctrine->getManager($name);
        Assert::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }

    public function log(): RecordingLogger
    {
        $logger = $this->kernel->getContainer()->get('logger');
        Assert::assertInstanceOf(RecordingLogger::class, $logger);

        return $logger;
    }
}
