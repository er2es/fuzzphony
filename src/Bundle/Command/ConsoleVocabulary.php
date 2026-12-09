<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @internal
 *
 * The one option vocabulary of the console commands: `--format=json` for structured output (`--json` stays as an alias),
 * `--apply` leaves a dry run (`--yes` stays as an alias), `--yes` confirms a destructive change, `--force` only overrides
 * a safety check. Old spellings stay defined, so a script that used them keeps working.
 */
trait ConsoleVocabulary
{
    /** True for `--format=json` or its alias `--json`; $deprecated adds a visible warning on stderr when the alias is used. */
    private static function wantsJson(InputInterface $input, OutputInterface $output, bool $deprecated = false): bool
    {
        $format = $input->getOption('format');
        if ($format !== 'text' && $format !== 'json') {
            throw new InvalidOptionException('--format must be text or json.');
        }
        $alias = $input->getOption('json') === true;
        if ($alias && $deprecated) {
            ($output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output)->writeln('<comment>The --json option is deprecated, use --format=json (removed in 2.0).</comment>');
        }

        return $alias || $format === 'json';
    }
}
