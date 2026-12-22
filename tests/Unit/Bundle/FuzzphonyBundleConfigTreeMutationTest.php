<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle;

use Fuzzphony\Bundle\FuzzphonyBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ConfigurationExtensionInterface;

/** The limits and defaults of fuzzphony.linkage.retrain, training and retention: each boundary value on both sides. */
final class FuzzphonyBundleConfigTreeMutationTest extends TestCase
{
    /**
     * @param array<string, mixed> $value
     *
     * @return array<string, mixed> the processed linkage section for `$section: $value` (e.g. retention: {audit_days: 0})
     */
    private function process(string $section, array $value): array
    {
        $extension = new FuzzphonyBundle()->getContainerExtension();
        self::assertInstanceOf(ConfigurationExtensionInterface::class, $extension);
        $configuration = $extension->getConfiguration([], new ContainerBuilder());
        self::assertNotNull($configuration);
        $config = new Processor()->processConfiguration($configuration, [['linkage' => ['pepper' => 'p', ...($section === 'training' ? ['training' => ['frequent_values' => $value]] : [$section => $value])]]]);
        $linkage = $config['linkage'];
        self::assertIsArray($linkage);
        $training = $linkage['training'] ?? null;
        $result = $section === 'training' ? (is_array($training) ? $training['frequent_values'] : null) : $linkage[$section];
        self::assertIsArray($result);

        /** @var array<string, mixed> $result */
        return $result;
    }

    /** @return iterable<string, array{0: string, 1: string, 2: int, 3: int|null}> section, key, lowest accepted, highest accepted (null = no upper limit) */
    public static function integerLimits(): iterable
    {
        yield 'retrain interval' => ['retrain', 'interval', 1, null];
        yield 'retrain max_per_day' => ['retrain', 'max_per_day', 1, 5];
        yield 'frequent floor' => ['training', 'floor', 20, null];
        yield 'audit_days' => ['retention', 'audit_days', 1, null];
        yield 'max_rows' => ['retention', 'max_rows', 1, 1000000];
        yield 'retention interval' => ['retention', 'interval', 1, null];
    }

    #[DataProvider('integerLimits')]
    public function testIntegerLimitsAreInclusiveOnBothSides(string $section, string $key, int $lowest, ?int $highest): void
    {
        self::assertSame($lowest, $this->process($section, [$key => $lowest])[$key]);
        self::assertSame($lowest + 1, $this->process($section, [$key => $lowest + 1])[$key]);
        try {
            $this->process($section, [$key => $lowest - 1]);
            self::fail($key . ' below the minimum must be refused');
        } catch (InvalidConfigurationException) {
            $this->addToAssertionCount(1);
        }
        if ($highest !== null) {
            self::assertSame($highest, $this->process($section, [$key => $highest])[$key]);
            $this->expectException(InvalidConfigurationException::class);
            $this->process($section, [$key => $highest + 1]);
        }
    }

    public function testTheDefaults(): void
    {
        $retrain = $this->process('retrain', []);
        self::assertSame(3600, $retrain['interval']);
        self::assertSame(1, $retrain['max_per_day']);
        self::assertNull($retrain['window']);
        self::assertSame(50, $this->process('training', [])['floor']);
        $retention = $this->process('retention', []);
        self::assertSame(
            ['audit_days' => 730, 'orphan_decisions_days' => 30, 'review_days' => 180, 'decisions_days' => null, 'clusters_days' => null, 'membership_days' => 365, 'max_rows' => 10000, 'interval' => 3600, 'window' => null],
            array_diff_key($retention, ['enabled' => 1]),
        );
    }

    /** @return iterable<string, array{0: string}> */
    public static function dayKeys(): iterable
    {
        foreach (['orphan_decisions_days', 'review_days', 'decisions_days', 'clusters_days', 'membership_days'] as $key) {
            yield $key => [$key];
        }
    }

    #[DataProvider('dayKeys')]
    public function testADayCountIsAnIntegerOfAtLeastOneOrNull(string $key): void
    {
        self::assertSame(1, $this->process('retention', [$key => 1])[$key]);
        self::assertSame(2, $this->process('retention', [$key => 2])[$key]);
        self::assertNull($this->process('retention', [$key => null])[$key]);
        foreach ([0, -1, '5', 1.5, true] as $bad) {
            try {
                $this->process('retention', [$key => $bad]);
                self::fail(var_export($bad, true) . ' must be refused for ' . $key);
            } catch (InvalidConfigurationException $e) {
                self::assertStringContainsString('Must be an integer of at least 1 (days), or null to keep.', $e->getMessage());
            }
        }
    }
}
