<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle\EasyAdmin;

use Fuzzphony\Bundle\EasyAdmin\VersionCheck;
use Fuzzphony\Core\Inspection\CheckStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** An EasyAdmin that searches the fields a user may not see is reported by the doctor. */
final class VersionCheckTest extends TestCase
{
    /** @return iterable<string, array{string, CheckStatus}> */
    public static function versions(): iterable
    {
        yield '4, before the fix' => ['4.29.17.0', CheckStatus::Warning];
        yield '4, with the fix' => ['4.29.18.0', CheckStatus::Ok];
        yield '4, later' => ['4.30.0.0', CheckStatus::Ok];
        yield '5.0' => ['5.0.0.0', CheckStatus::Warning];
        yield '5, before the fix' => ['5.10.3.0', CheckStatus::Warning];
        yield '5, with the fix' => ['5.10.4.0', CheckStatus::Ok];
        yield '5, later' => ['5.12.0.0', CheckStatus::Ok];
        yield 'a branch' => ['dev-main', CheckStatus::Ok];
        yield 'not known' => ['', CheckStatus::Ok];
    }

    #[DataProvider('versions')]
    public function testAVersionThatSearchesHiddenFieldsIsAWarning(string $version, CheckStatus $status): void
    {
        $check = VersionCheck::of($version);

        self::assertSame($status, $check->status);
        self::assertSame('EasyAdmin version', $check->name);
        self::assertSame($status === CheckStatus::Warning, str_contains((string) $check->fix, 'composer update easycorp/easyadmin-bundle'));
    }
}
