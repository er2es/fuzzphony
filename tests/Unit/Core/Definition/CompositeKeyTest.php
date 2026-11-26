<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Core\Definition;

use Fuzzphony\Core\Definition\CompositeKey;
use Fuzzphony\Core\Definition\IdType;
use Fuzzphony\Core\Exception\InvalidArgument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CompositeKeyTest extends TestCase
{
    /** @return list<list<string>> parts that try to break the encoding */
    public static function adversarialParts(): array
    {
        return [
            ['10', '2'],
            ['ACME', 'a|b'],
            ['|', '|'],
            ['', ''],
            ['', '|'],
            ['%', '%%'],
            ['%7C', '%25'],
            ['%7c', '%2'],
            ['%257C', '|%7C|'],
            ['a\\b', '\\|'],
            ["e\u{301}", "\u{e9}"], // NFD and NFC stay two different keys
            ['😀', 'ű:ő'],
            ['*', '*:kind'],
            [':', 'a:b'],
            [str_repeat('x|%', 1333), 'y'],
            ['007', '-0'],
            ['a', 'b', 'c', 'd'],
        ];
    }

    #[DataProvider('adversarialParts')]
    public function testDecodeIsTheInverseOfEncode(string ...$parts): void
    {
        $parts = array_values($parts);
        $key = CompositeKey::encode($parts);

        self::assertSame($parts, CompositeKey::decode($key));
        self::assertCount(count($parts), explode('|', $key), 'no raw delimiter survives the encoding of a part');
    }

    public function testTheEncodingIsInjectiveOverTheCorpus(): void
    {
        $seen = [];
        foreach (self::adversarialParts() as $parts) {
            $seen[CompositeKey::encode($parts)][] = $parts;
        }

        self::assertCount(count(self::adversarialParts()), $seen, 'two different tuples never share a key');
    }

    public function testOnlyThePercentSignAndTheDelimiterAreEscaped(): void
    {
        self::assertSame('10|2', CompositeKey::encode(['10', '2']));
        self::assertSame('ACME|a%7Cb', CompositeKey::encode(['ACME', 'a|b']));
        self::assertSame('100%25|%257C', CompositeKey::encode(['100%', '%7C']));
        self::assertSame('a:b|*|ű', CompositeKey::encode(['a:b', '*', 'ű']));
        self::assertSame(['a|b', '%7C'], CompositeKey::decode('a%7Cb|%257C'));
    }

    public function testACompositeKeyAlwaysContainsTheDelimiterSoItNeverEqualsAReservedRebuildKey(): void
    {
        self::assertStringContainsString('|', self::orderLines()->canonical(['order_id' => 1, 'line_no' => 2]));
    }

    public function testCanonicalAcceptsAnAssociativeArrayOrAnEncodedKey(): void
    {
        $key = self::orderLines();

        self::assertSame('10|2', $key->canonical(['order_id' => 10, 'line_no' => 2]));
        self::assertSame('10|2', $key->canonical(['line_no' => '2', 'order_id' => '10']), 'parts are put in declaration order');
        self::assertSame('10|2', $key->canonical('10|2'));
        self::assertSame('-9223372036854775808|9223372036854775807', $key->canonical('-9223372036854775808|9223372036854775807'));
    }

    public function testUuidAndStringParts(): void
    {
        $key = new CompositeKey(['tenant' => IdType::Uuid, 'code' => IdType::String]);

        self::assertSame('0a0b0c0d-0000-4000-8000-0000000000ff|a%7Cb', $key->canonical(['tenant' => '0A0B0C0D-0000-4000-8000-0000000000FF', 'code' => 'a|b']), 'a uuid is lowercased');
        self::assertSame('0a0b0c0d-0000-4000-8000-0000000000ff|', $key->canonical('0A0B0C0D-0000-4000-8000-0000000000FF|'), 'an empty string part is a value');
        self::assertSame('0a0b0c0d-0000-4000-8000-0000000000ff|5', $key->canonical(['tenant' => '0a0b0c0d-0000-4000-8000-0000000000ff', 'code' => 5]));
        self::assertSame(['tenant' => '0a0b0c0d-0000-4000-8000-0000000000ff', 'code' => 'a|b'], $key->parts('0a0b0c0d-0000-4000-8000-0000000000ff|a%7Cb'));
    }

    public function testPartsAreTyped(): void
    {
        self::assertSame(['order_id' => 10, 'line_no' => -2], self::orderLines()->parts('10|-2'));
    }

    /** @return array<string, array{array<array-key, mixed>|string, string}> */
    public static function rejected(): array
    {
        $long = str_repeat('x', CompositeKey::MAX_BYTES);

        return [
            'one part' => ['10', 'wrong number of parts (expected 2)'],
            'three parts' => ['10|2|3', 'wrong number of parts (expected 2)'],
            'leading zero' => ['007|2', 'part order_id is not an integer'],
            'plus sign' => ['+7|2', 'part order_id is not an integer'],
            'minus zero' => ['-0|2', 'part order_id is not an integer'],
            'blank' => [' 7|2', 'part order_id is not an integer'],
            'empty int' => ['|2', 'part order_id is not an integer'],
            'above bigint' => ['9223372036854775808|2', 'part order_id is not an integer'],
            'below bigint' => ['10|-9223372036854775809', 'part line_no is not an integer'],
            'float' => [['order_id' => 1.5, 'line_no' => 2], 'part order_id is not an integer'],
            'null part' => [['order_id' => null, 'line_no' => 2], 'part order_id is NULL'],
            'missing part' => [['order_id' => 1], 'part line_no is missing'],
            'unknown part' => [['order_id' => 1, 'line_no' => 2, 'lineNo' => 3], 'unknown part "lineNo" (parts: order_id, line_no)'],
            'list instead of map' => [[1, 2], 'unknown part "0" (parts: order_id, line_no)'],
            'too long' => [$long . '|2', 'longer than 8192 bytes'],
        ];
    }

    /** @param array<array-key, mixed>|string $input */
    #[DataProvider('rejected')]
    public function testABadKeyIsRefusedWithoutEchoingItsValue(array|string $input, string $message): void
    {
        try {
            self::orderLines()->canonical($input);
            self::fail('accepted');
        } catch (InvalidArgument $e) {
            self::assertStringContainsString($message, $e->getMessage());
            foreach (is_array($input) ? $input : [$input] as $value) {
                if (is_scalar($value) && strlen((string) $value) > 2) {
                    self::assertStringNotContainsString((string) $value, $e->getMessage(), 'no value of the key in the message');
                }
            }
        }
    }

    /** @return array<string, array{string}> */
    public static function badStrings(): array
    {
        return [
            'lone percent' => ['1|a%b'],
            'lowercase escape' => ['1|a%7cb'],
            'escaped other char' => ['1|%41'],
            'NUL byte' => ["1|a\0b"],
            'invalid UTF-8' => ["1|a\xC3"],
        ];
    }

    #[DataProvider('badStrings')]
    public function testANonCanonicalOrUnstorableStringPartIsRefused(string $input): void
    {
        $this->expectException(InvalidArgument::class);
        $this->expectExceptionMessage('part code');

        (new CompositeKey(['id' => IdType::Int, 'code' => IdType::String]))->canonical($input);
    }

    public function testABadUuidIsRefused(): void
    {
        $this->expectException(InvalidArgument::class);
        $this->expectExceptionMessage('part tenant is not a UUID');

        (new CompositeKey(['tenant' => IdType::Uuid, 'id' => IdType::Int]))->canonical('0a0b0c0d00004000800000000000ff00|1');
    }

    public function testTheLengthLimitIsTheSameForAKeyStringAndAnArrayOfParts(): void
    {
        $key = new CompositeKey(['a' => IdType::String, 'b' => IdType::String]);
        // two parts of 4096 bytes: each fits alone, the encoded key "<a>|<b>" (8193 bytes) does not
        $half = str_repeat('x', CompositeKey::MAX_BYTES / 2);
        foreach ([$half . '|' . $half, ['a' => $half, 'b' => $half]] as $input) {
            try {
                $key->canonical($input);
                self::fail('accepted');
            } catch (InvalidArgument $e) {
                self::assertStringContainsString('longer than 8192 bytes', $e->getMessage());
                self::assertStringNotContainsString('xxxx', $e->getMessage());
            }
        }
        // escaping counts: 2730 "%" become 8190 bytes, one more part byte and the delimiter pass the limit in both forms
        $escaped = str_repeat('%', 2730);
        foreach ([CompositeKey::encode([$escaped, 'yz']), ['a' => $escaped, 'b' => 'yz']] as $input) {
            try {
                $key->canonical($input);
                self::fail('accepted');
            } catch (InvalidArgument $e) {
                self::assertStringContainsString('longer than 8192 bytes', $e->getMessage());
            }
        }
        $fits = str_repeat('x', CompositeKey::MAX_BYTES - 2);
        self::assertSame($fits . '|y', $key->canonical($fits . '|y'));
        self::assertSame($fits . '|y', $key->canonical(['a' => $fits, 'b' => 'y']));
    }

    public function testNamesAndArity(): void
    {
        self::assertSame(['order_id', 'line_no'], self::orderLines()->names());
        self::assertSame(2, self::orderLines()->arity());
    }

    private static function orderLines(): CompositeKey
    {
        return new CompositeKey(['order_id' => IdType::Int, 'line_no' => IdType::Int]);
    }
}
