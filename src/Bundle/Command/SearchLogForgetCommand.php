<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Exception\InvalidArgument;
use Fuzzphony\Core\Fuzzphony;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal The fuzzphony:search-log:forget console command (GDPR erasure from the search log); its CLI is public, the class is not.
 * Prints only counts: the user, ip and query text are what is being erased, so they never go to the output or the shell history of a log.
 */
#[AsCommand(name: 'fuzzphony:search-log:forget', description: 'Erase the search log records of one person: by --user (actor id), --ip and/or --query text')]
final class SearchLogForgetCommand extends Command
{
    use ConsoleVocabulary;

    public function __construct(private readonly Fuzzphony $fuzzphony)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'The actor user id the gate recorded (alias: --actor)')
            ->addOption('actor', null, InputOption::VALUE_REQUIRED, 'Same as --user')
            ->addOption('ip', null, InputOption::VALUE_REQUIRED, 'The client ip (only logged with search_log.ip)')
            ->addOption('query', null, InputOption::VALUE_REQUIRED, 'The query text (matches the typed text or its normalised form)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only count the records that would be deleted')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output: text (default) or json (the count)', 'text')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Alias of --format=json');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $json = self::wantsJson($input, $output, true); // validated before anything is changed
        $io = new SymfonyStyle($input, $output);
        $user = self::text($input->getOption('user')) ?? self::text($input->getOption('actor'));
        $dry = $input->getOption('dry-run') === true;
        try {
            $count = $this->fuzzphony->analytics()->forget($user, self::text($input->getOption('query')), self::text($input->getOption('ip')), $dry);
        } catch (InvalidArgument $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        } catch (FuzzphonyException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        if ($json) {
            $output->writeln(json_encode(['dry_run' => $dry, 'records' => $count], \JSON_THROW_ON_ERROR));

            return Command::SUCCESS;
        }
        $io->success($dry ? sprintf('Dry run: %d search log records would be deleted; nothing was changed.', $count) : sprintf('Deleted %d search log records.', $count));

        return Command::SUCCESS;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
