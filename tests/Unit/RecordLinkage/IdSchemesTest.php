<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\RecordLinkage\Compare\IdSchemes;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IdSchemesTest extends TestCase
{
    /** @return iterable<string, array{string, string, bool}> scheme, written id, valid */
    public static function vectors(): iterable
    {
        // adóazonosító jel: 10 digits, starts with 8, tenth = sum(i * d_i) mod 11
        yield 'tax id minimal' => ['hu.tax_id', '8000000008', true];
        yield 'tax id 2' => ['hu.tax_id', '8 123 456 786', true];
        yield 'tax id wrong check digit' => ['hu.tax_id', '8123456787', false];
        yield 'tax id does not start with 8' => ['hu.tax_id', '7123456786', false];
        yield 'tax id remainder 10 is never issued' => ['hu.tax_id', '8123456760', false];
        yield 'tax id too short' => ['hu.tax_id', '812345678', false];
        yield 'tax id letters stripped' => ['hu.tax_id', 'ABC', false];
        // adószám: 8 digits (check digit = (10 - sum(9,7,3,1,9,7,3) mod 10) mod 10) + VAT code + county
        yield 'tax number telekom' => ['hu.tax_number', '10773381-2-41', true];
        yield 'tax number core only' => ['hu.tax_number', '10773381', true];
        yield 'tax number synthetic' => ['hu.tax_number', '12345676-2-42', true];
        yield 'tax number wrong check digit' => ['hu.tax_number', '10773382-2-41', false];
        yield 'tax number county 51' => ['hu.tax_number', '12345676-2-51', true];
        yield 'tax number county 21 does not exist' => ['hu.tax_number', '12345676-2-21', false];
        yield 'tax number county 45 does not exist' => ['hu.tax_number', '12345676-2-45', false];
        yield 'tax number county 01 does not exist' => ['hu.tax_number', '12345676-2-01', false];
        yield 'tax number vat code 0' => ['hu.tax_number', '12345676-0-42', false];
        yield 'tax number vat code 6' => ['hu.tax_number', '12345676-6-42', false];
        yield 'tax number 9 digits' => ['hu.tax_number', '123456762', false];
        // cégjegyzékszám cc-ff-nnnnnn (format only)
        yield 'company reg' => ['hu.company_reg', '01-09-123456', true];
        yield 'company reg court 21' => ['hu.company_reg', '21-09-123456', false];
        yield 'company reg court 00' => ['hu.company_reg', '00-09-123456', false];
        yield 'company reg unknown form' => ['hu.company_reg', '01-99-123456', false];
        yield 'company reg short' => ['hu.company_reg', '01-09-12345', false];
        // UK / US formats
        yield 'uk company number digits' => ['en.uk_company', '12345678', true];
        yield 'uk company number scottish' => ['en.uk_company', 'sc123456', true];
        yield 'uk company number 7 digits' => ['en.uk_company', '1234567', false];
        yield 'nino' => ['en.uk_nino', 'AB 12 34 56 C', true];
        yield 'nino without suffix' => ['en.uk_nino', 'AB123456', true];
        yield 'nino banned prefix BG' => ['en.uk_nino', 'BG123456A', false];
        yield 'nino banned prefix ZZ' => ['en.uk_nino', 'ZZ123456A', false];
        yield 'nino first letter D' => ['en.uk_nino', 'DA123456A', false];
        yield 'nino second letter O' => ['en.uk_nino', 'AO123456A', false];
        yield 'nino suffix E' => ['en.uk_nino', 'AB123456E', false];
        yield 'ein' => ['en.us_ein', '12-3456789', true];
        yield 'ein prefix 07 unassigned' => ['en.us_ein', '07-1234567', false];
        yield 'ein 8 digits' => ['en.us_ein', '12-345678', false];
        yield 'generic' => ['generic', 'AB-12', true];
        yield 'generic too short' => ['generic', 'A-1', false];
    }

    #[DataProvider('vectors')]
    public function testChecksumAndFormatVectors(string $scheme, string $written, bool $valid): void
    {
        $scheme = (new IdSchemes(PackLoader::load(['hu', 'en'])))->get($scheme);

        self::assertSame($valid, $scheme->isValid($scheme->normalize($written)));
    }

    public function testNormalisation(): void
    {
        $schemes = new IdSchemes(PackLoader::load(['hu', 'en']));

        self::assertSame('8123456786', $schemes->get('hu.tax_id')->normalize('812-345 6786'));
        self::assertSame('AB123456C', $schemes->get('en.uk_nino')->normalize('ab 12 34 56 c'));
        self::assertSame('ABC12', $schemes->get('generic')->normalize('abc-12'));
        self::assertSame('generic', $schemes->get('generic')->name);
    }

    public function testCores(): void
    {
        $schemes = new IdSchemes(PackLoader::load(['hu', 'en']));

        self::assertSame('10773381', $schemes->get('hu.tax_number')->core('10773381241'));
        self::assertNull($schemes->get('hu.tax_number')->core('1077'));
        self::assertSame('AB123456', $schemes->get('en.uk_nino')->core('AB123456C'));
        self::assertNull($schemes->get('en.uk_nino')->core('AB123456'));
        self::assertNull($schemes->get('hu.tax_id')->core('8123456786'));
    }

    public function testOnlyTheSchemesOfThePackAreOffered(): void
    {
        $schemes = new IdSchemes(PackLoader::load(['en']));

        self::assertSame(['generic', 'en.uk_company', 'en.uk_nino', 'en.us_ein'], $schemes->available());
        self::assertSame('en.us_ein', $schemes->get('en.us_ein')->name);
        $this->expectException(InvalidDefinition::class);
        $this->expectExceptionMessageMatches('/unknown scheme "hu\.tax_id".*did you mean.*offered: generic, en\.uk_company/s');
        $schemes->get('hu.tax_id');
    }

    public function testUnknownSchemeWithoutAClosestHint(): void
    {
        try {
            (new IdSchemes(PackLoader::load(['hu'])))->get('zzzzzzzzzzzzzzzz');
            self::fail('expected an exception');
        } catch (InvalidDefinition $e) {
            self::assertStringNotContainsString('did you mean', $e->getMessage());
        }
    }

    public function testCompanyRegistrationFormCodesComeFromThePack(): void
    {
        $dir = sys_get_temp_dir() . '/fz-pack-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/hu.php', "<?php return ['company_reg_forms' => ['99']];");
        try {
            $schemes = new IdSchemes(PackLoader::load(['hu'], [$dir]));
            self::assertTrue($schemes->get('hu.company_reg')->isValid('0199123456'));
            self::assertTrue($schemes->get('hu.company_reg')->isValid('0109123456'), 'the shipped codes stay');
        } finally {
            unlink($dir . '/hu.php');
            rmdir($dir);
        }
    }
}
