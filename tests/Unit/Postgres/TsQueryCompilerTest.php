<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Postgres;

use Fuzzphony\Core\Query\Ast\AllOf;
use Fuzzphony\Core\Query\Ast\AnyOf;
use Fuzzphony\Core\Query\Ast\Node;
use Fuzzphony\Core\Query\Ast\Term;
use Fuzzphony\Core\Query\QueryParser;
use Fuzzphony\Engine\Postgres\Sql\TsQueryCompiler;
use Fuzzphony\Tests\Fixtures\Indexes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TsQueryCompilerTest extends TestCase
{
    /** @return iterable<string, array{string, string|null}> */
    public static function cases(): iterable
    {
        yield 'term' => ['Mouse', "'mouse'"];
        yield 'and' => ['wireless mouse', "('wireless' & 'mouse')"];
        yield 'or' => ['mouse | trackpad', "('mouse' | 'trackpad')"];
        yield 'not' => ['mouse -cable', "('mouse' & !'cable')"];
        yield 'phrase' => ['"usb receiver"', "('usb' <-> 'receiver')"];
        yield 'prefix' => ['keyb*', "'keyb':*"];
        yield 'field weight' => ['name:mouse', "'mouse':A"];
        yield 'field prefix weight' => ['brand:logi*', "'logi':*B"];
        yield 'field phrase' => ['brand:"logitech g"', "('logitech':B <-> 'g':B)"];
        yield 'hyphenated word' => ['e-mail', "('e' <-> 'mail')"];
        yield 'unicode' => ['Egér', "'egér'"];
        yield 'groups' => ['(mouse OR trackpad) -cable', "(('mouse' | 'trackpad') & !'cable')"];
        yield 'quotes and stray syntax are neutralised' => ["x' | !'y') --", "('x' | !'y')"];
        yield 'an excluded word of a known field is left to the field check' => ['mouse -brand:logitech', "'mouse'"];
        yield 'an excluded word of an unknown field stays' => ['mouse -colour:red', "('mouse' & !'red')"];
        yield 'an OR with an excluded word of a known field sets no condition (dropping the branch would narrow it)' => ['wireless (mouse | -brand:logitech)', "'wireless'"];
        yield 'an OR with an AND of only excluded known-field words sets no condition' => ['wireless (mouse | (-brand:sony -brand:logitech))', "'wireless'"];
        yield 'an OR with an excluded word of no field keeps it' => ['wireless (mouse | -cable)', "('wireless' & ('mouse' | !'cable'))"];
        yield 'an excluded group with a known-field word is left to the field check' => ['mouse -(brand:sony | cable)', "'mouse'"];
        yield 'an excluded group without one stays' => ['mouse -(sony | cable)', "('mouse' & !('sony' | 'cable'))"];
    }

    #[DataProvider('cases')]
    public function testCompile(string $input, ?string $expected): void
    {
        $root = (new QueryParser())->parse($input)->root;
        self::assertNotNull($root);

        self::assertSame($expected, (new TsQueryCompiler(Indexes::products()))->compile($root));
    }

    public function testUnknownFieldFallsBackToAllFieldsWithAWarning(): void
    {
        $compiler = new TsQueryCompiler(Indexes::products());
        $root = (new QueryParser())->parse('colour:red')->root;
        self::assertNotNull($root);

        self::assertSame("'red'", $compiler->compile($root));
        self::assertSame(['Unknown field "colour"; searched in all fields instead.'], $compiler->warnings());
    }

    public function testLexemesContainOnlyLettersAndDigits(): void
    {
        self::assertSame(['o', 'reilly', '3s', 'ütvefúró'], TsQueryCompiler::lexemes("O'Reilly <3S> Ütvefúró;"));
    }

    public function testAGroupWithOneSurvivingChildReturnsItDirectly(): void
    {
        $compiled = (new TsQueryCompiler(Indexes::products()))->compile(new AllOf([new Term('mouse'), new Term('+++')]));

        self::assertSame("'mouse'", $compiled);
    }

    public function testAnOrBranchThatIsEmptyIsStillJustDropped(): void
    {
        $compiled = (new TsQueryCompiler(Indexes::products()))->compile(new AllOf([new Term('wireless'), new AnyOf([new Term('+++'), new Term('mouse')])]));

        self::assertSame("('wireless' & 'mouse')", $compiled, 'unlike a branch left to the field check');
    }

    public function testAGroupWhereEveryChildDropsToNothingCompilesToNull(): void
    {
        $compiled = (new TsQueryCompiler(Indexes::products()))->compile(new AllOf([new Term('+++'), new Term('$$$')]));

        self::assertNull($compiled);
    }

    public function testANodeTypeTheCompilerDoesNotKnowCompilesToNothing(): void
    {
        $unknown = new class implements Node {
            #[\Override]
            public function __toString(): string
            {
                return 'unknown';
            }
        };

        self::assertNull((new TsQueryCompiler(Indexes::products()))->compile($unknown));
    }

    public function testFieldScopeDetection(): void
    {
        $compiler = new TsQueryCompiler(Indexes::products());
        $cases = [
            'brand:sony' => true,
            'mouse -brand:sony' => true,
            '(mouse | name:pad) cable' => true,
            'mouse' => false,
            'colour:red' => false,
            'mouse -cable' => false,
            'mouse -(brand:sony | cable)' => true,
        ];
        foreach ($cases as $query => $expected) {
            $root = (new QueryParser())->parse($query)->root;
            self::assertNotNull($root);
            self::assertSame($expected, $compiler->hasFieldScope($root), $query);
        }
    }

    public function testTheLookupFormKeepsTheWordsAndDropsTheOrderAndTheWeights(): void
    {
        $root = (new \Fuzzphony\Core\Query\QueryParser())->parse('"usb receiver" wi-fi mouse*')->root;
        self::assertNotNull($root);

        self::assertSame("(('usb' & 'receiver') & ('wi' & 'fi') & 'mouse':*)", (new TsQueryCompiler(Indexes::products(), false, true))->compile($root));
        self::assertSame("(('usb' <-> 'receiver') & ('wi' <-> 'fi') & 'mouse':*)", (new TsQueryCompiler(Indexes::products()))->compile($root));
        $scoped = (new QueryParser())->parse('name:"usb receiver" brand:sony name:mou*')->root;
        self::assertNotNull($scoped);
        self::assertSame("(('usb':A <-> 'receiver':A) & 'sony':B & 'mou':*A)", (new TsQueryCompiler(Indexes::products()))->compile($scoped));
        self::assertSame("(('usb' & 'receiver') & 'sony' & 'mou':*)", (new TsQueryCompiler(Indexes::products(), false, true))->compile($scoped), 'the weight labels are left out, a prefix stays');
    }
}
