<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Tools;

use Fuzzphony\Bundle\FuzzphonyBundle;
use Fuzzphony\Core\Analytics\IpMode;
use Fuzzphony\Tools\BcCheck;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../tools/BcCheck.php';

/** The BC check behind `php tools/bc-check.php`: it flags a removal or narrowing, ignores an addition, and treats experimental code as warn-only. */
final class BcCheckTest extends TestCase
{
    private const array FIND = ['static' => false, 'params' => [['name' => 'id', 'type' => 'string|int', 'optional' => false, 'variadic' => false, 'byRef' => false]], 'return' => '?string'];

    /**
     * @param array<string, mixed> $methods
     * @param array<string, mixed> $constants
     *
     * @return array<string, mixed>
     */
    private static function api(array $methods, array $constants = ['LIMIT' => 10]): array
    {
        return ['classes' => ['A' => ['kind' => 'final class', 'stability' => 'stable', 'constants' => $constants, 'cases' => [], 'properties' => [], 'methods' => $methods]], 'config' => ['a' => 'ScalarNode'], 'commands' => []];
    }

    public function testTheSnapshotDescribesAClassByReflection(): void
    {
        $snapshot = BcCheck::snapshot([FixtureApi::class], [], FuzzphonyBundle::class);

        self::assertSame(
            ['kind' => 'final class', 'stability' => 'stable', 'constants' => ['LIMIT' => 10], 'cases' => [], 'properties' => [], 'methods' => ['find' => self::FIND]],
            $snapshot['classes'][FixtureApi::class],
        );
    }

    public function testARemovedMethodIsFoundAndAnAddedOneIsIgnored(): void
    {
        $baseline = self::api(['find' => self::FIND]);
        self::assertSame([], BcCheck::compare($baseline, $baseline));
        self::assertSame([['id' => 'A::find() removed', 'experimental' => false]], BcCheck::compare($baseline, self::api([])));

        $grown = self::api(['find' => ['params' => [...self::FIND['params'], ['name' => 'extra', 'type' => 'int', 'optional' => true, 'variadic' => false, 'byRef' => false]]] + self::FIND, 'brandNew' => ['static' => false, 'params' => [], 'return' => 'int']], ['LIMIT' => 10, 'NEW' => 1]);
        $grown['commands'] = ['x:new' => ['arguments' => [], 'options' => []]];
        $grown['config'] = ['a' => 'ScalarNode', 'new_key' => 'ScalarNode'];
        self::assertSame([], BcCheck::compare($baseline, $grown));
    }

    public function testAChangedLinkageDefaultIsAWarningAndAFrozenSnapshotIsTaken(): void
    {
        $baseline = self::api([]) + ['defaults' => ['linkage.retrain.interval' => '3600', 'linkage.x' => '1']];
        $live = ['defaults' => ['linkage.retrain.interval' => '60', 'linkage.x' => '1']] + $baseline;

        self::assertSame([['id' => 'config linkage.retrain.interval default changed from 3600 to 60', 'experimental' => true]], BcCheck::compare($baseline, $live));
        self::assertSame('3600', BcCheck::snapshot([], [], FuzzphonyBundle::class)['defaults']['linkage.retrain.interval'] ?? null);
    }

    public function testNarrowingIsAViolation(): void
    {
        $baseline = self::api(['find' => self::FIND]);
        $live = self::api(['find' => ['params' => [['name' => 'id', 'type' => 'int'] + self::FIND['params'][0]], 'return' => 'string|null|int'] + self::FIND], ['LIMIT' => 5]);
        $ids = array_column(BcCheck::compare($baseline, $live), 'id');
        sort($ids);

        self::assertSame(['A::LIMIT constant value changed', 'A::find() parameter $id type narrowed', 'A::find() return type widened or removed'], $ids);
    }

    public function testTheSnapshotCoversCasesAndConfig(): void
    {
        $snapshot = BcCheck::snapshot([IpMode::class], [], FuzzphonyBundle::class);

        self::assertSame('enum', $snapshot['classes'][IpMode::class]['kind']);
        self::assertNotSame([], $snapshot['classes'][IpMode::class]['cases']);
        self::assertSame('ArrayNode', $snapshot['config']['connections'] ?? null);
    }

    public function testExperimentalViolationsOnlyWarnAndWaiversAreHonoured(): void
    {
        $violations = [
            ['id' => 'A removed', 'experimental' => false],
            ['id' => 'B removed', 'experimental' => false],
            ['id' => 'C removed', 'experimental' => true],
        ];
        $result = BcCheck::judge($violations, ['B removed', 'unused']);

        self::assertSame(['A removed'], $result['errors']);
        self::assertSame(['C removed'], $result['warnings']);
        self::assertSame(['B removed'], $result['waived']);
        self::assertSame(['unused'], $result['unused']);
    }

    public function testACommandOptionRemovalAndANewRequiredArgumentAreViolations(): void
    {
        $opt = ['shortcut' => '', 'acceptValue' => false, 'valueRequired' => false, 'array' => false];
        $baseline = ['commands' => ['fuzzphony:linkage:x' => ['arguments' => [], 'options' => ['force' => $opt]], 'fuzzphony:y' => ['arguments' => [], 'options' => []]]];
        $live = ['commands' => ['fuzzphony:linkage:x' => ['arguments' => [], 'options' => []], 'fuzzphony:y' => ['arguments' => ['n' => ['required' => true, 'array' => false]], 'options' => []]]];

        self::assertSame([
            ['id' => 'command fuzzphony:linkage:x option --force removed', 'experimental' => true],
            ['id' => 'command fuzzphony:y new required argument n', 'experimental' => false],
        ], BcCheck::compare($baseline, $live));
    }
}

/** @internal fixture */
final class FixtureApi
{
    public const int LIMIT = 10;

    public function find(string|int $id): ?string
    {
        return $id === 0 ? null : (string) $id;
    }
}
