<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle;

use Fuzzphony\Bundle\Command\ConsoleVocabulary;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

final class ConsoleVocabularyTest extends TestCase
{
    /** @return list<array{array<string, mixed>, string}> */
    public static function spellings(): array
    {
        return [
            [[], 'text'],
            [['--format' => 'text'], 'text'],
            [['--format' => 'json'], 'json'],
            [['--json' => true], 'json'],
        ];
    }

    /** @param array<string, mixed> $input */
    #[\PHPUnit\Framework\Attributes\DataProvider('spellings')]
    public function testBothSpellingsAskForJson(array $input, string $expected): void
    {
        $tester = new CommandTester(self::command(false));
        $tester->execute($input);

        self::assertSame($expected, trim($tester->getDisplay()));
    }

    public function testTheAliasOfACoreCommandWarns(): void
    {
        $tester = new CommandTester(self::command(true));
        $tester->execute(['--json' => true]);
        self::assertStringContainsString('--json option is deprecated, use --format=json', $tester->getDisplay());

        $tester->execute(['--format' => 'json']);
        self::assertSame('json', trim($tester->getDisplay()));
    }

    public function testAnUnknownFormatIsRefused(): void
    {
        $this->expectException(InvalidOptionException::class);
        (new CommandTester(self::command(false)))->execute(['--format' => 'xml']);
    }

    private static function command(bool $deprecated): Command
    {
        return new class ($deprecated) extends Command {
            use ConsoleVocabulary;

            public function __construct(private readonly bool $deprecated)
            {
                parent::__construct('t');
            }

            #[\Override]
            protected function configure(): void
            {
                $this->addOption('format', null, InputOption::VALUE_REQUIRED, '', 'text')->addOption('json', null, InputOption::VALUE_NONE, '');
            }

            #[\Override]
            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                $output->writeln(self::wantsJson($input, $output, $this->deprecated) ? 'json' : 'text');

                return 0;
            }
        };
    }
}
