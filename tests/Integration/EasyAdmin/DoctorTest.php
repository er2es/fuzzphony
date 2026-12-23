<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\EasyAdmin;

use Fuzzphony\Tests\Fixtures\EasyAdmin\Entity\Item;

/** What `fuzzphony:doctor` says about the indexes of the admin: a list without its index still works, so it is a warning and no error. */
final class DoctorTest extends AdminTestCase
{
    private const string DOCTOR = 'fuzzphony:doctor';

    public function testAListWithoutItsIndexIsOneWarning(): void
    {
        self::rowsChanged();
        self::assertWarned('the index is missing or outdated');
        self::on()->console('fuzzphony:schema', ['--apply' => true]);
        self::assertWarned('the index is not filled yet');

        self::on()->console('fuzzphony:easyadmin', ['--apply' => true]);
        $healthy = self::on()->console(self::DOCTOR, ['--strict' => true]);
        self::assertStringContainsString('All checks passed.', $healthy);
        self::assertStringContainsString('EasyAdmin version', $healthy);
        self::assertSame('1', self::metric('fuzzphony_doctor_check', 'EasyAdmin version'));
    }

    /** The one warning, with the command that repairs it, in every format; a deployment can stop at it with --strict. */
    private static function assertWarned(string $state): void
    {
        $report = self::on()->console(self::DOCTOR, ['index' => self::index()]);
        self::assertMatchesRegularExpression("/! +EasyAdmin search +EasyAdmin's own search answers this list: {$state}/", $report);
        self::assertStringContainsString('Fix for "EasyAdmin search": bin/console fuzzphony:easyadmin --apply', $report);
        self::assertSame(1, substr_count($report, 'Fix for'));
        self::assertStringContainsString('Healthy, with warnings.', $report);

        self::on()->console(self::DOCTOR, ['--strict' => true], 1);
        self::assertSame('0', self::metric('fuzzphony_doctor_check', 'EasyAdmin search'));
    }

    private static function metric(string $name, string $check): string
    {
        $found = preg_match(sprintf('/^%s\{index="%s",check="%s"\} (\d+)$/m', $name, self::index(), $check), self::on()->console(self::DOCTOR, ['--format' => 'prometheus']), $metric);

        return $found === 1 ? $metric[1] : 'missing';
    }

    private static function index(): string
    {
        return (string) self::on()->state(Item::class)['index'];
    }
}
