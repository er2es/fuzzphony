<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\RecordLinkage\Maintenance\RetrainSchedule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RetrainScheduleTest extends TestCase
{
    public function testNoWindowIsAlwaysOpen(): void
    {
        self::assertTrue((new RetrainSchedule())->open((float) strtotime('2026-11-27 12:00:00')));
    }

    public function testAWindowIncludesItsStartAndExcludesItsEnd(): void
    {
        $schedule = new RetrainSchedule(window: '02:00-05:00');

        self::assertFalse($schedule->open((float) strtotime('2026-11-27 01:59:00')));
        self::assertTrue($schedule->open((float) strtotime('2026-11-27 02:00:00')));
        self::assertTrue($schedule->open((float) strtotime('2026-11-27 04:59:00')));
        self::assertFalse($schedule->open((float) strtotime('2026-11-27 05:00:00')));
    }

    public function testAWindowMayWrapOverMidnight(): void
    {
        $schedule = new RetrainSchedule(window: '22:00-04:00');

        self::assertTrue($schedule->open((float) strtotime('2026-11-27 23:30:00')));
        self::assertTrue($schedule->open((float) strtotime('2026-11-27 03:59:00')));
        self::assertFalse($schedule->open((float) strtotime('2026-11-27 12:00:00')));
    }

    /** @return iterable<string, array{int, int, string|null}> */
    public static function invalid(): iterable
    {
        yield 'zero interval' => [0, 1, null];
        yield 'no trainings a day' => [60, 0, null];
        yield 'more than the versions kept' => [60, 6, null];
        yield 'not a window' => [60, 1, '2am-5am'];
        yield 'hour 24' => [60, 1, '24:00-05:00'];
        yield 'empty window' => [60, 1, '02:00-02:00'];
    }

    #[DataProvider('invalid')]
    public function testWrongValuesFailEarly(int $interval, int $perDay, ?string $window): void
    {
        $this->expectException(InvalidConfiguration::class);

        new RetrainSchedule($interval, $perDay, $window);
    }
}
