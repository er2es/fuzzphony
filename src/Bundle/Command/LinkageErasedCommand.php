<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Privacy\LinkagePrivacy;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal (experimental) The fuzzphony:linkage:erased console command: exports a profile's erasure block list (versioned JSON lines,
 * digests only, MAC with the database's salt) to keep outside the database, and imports it after a restore (re-lists every entry and
 * erases the restored rows of listed keys). Runs as system.
 */
#[AsCommand(name: self::NAME, description: '(experimental) Export the erasure block list of a profile, or import it after a backup restore')]
final class LinkageErasedCommand extends Command
{
    public const string NAME = 'fuzzphony:linkage:erased';

    public function __construct(private readonly LinkagePrivacy $privacy)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('profile', InputArgument::REQUIRED, 'Linkage profile name (with dedupe)')
            ->addOption('export', null, InputOption::VALUE_REQUIRED, 'Write the block list to this file ("-" = standard output)')
            ->addOption('import', null, InputOption::VALUE_REQUIRED, 'Re-apply an export after a restore')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Export one tenant only');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $export = $input->getOption('export');
        $import = $input->getOption('import');
        if (is_string($export) === is_string($import)) {
            $io->error('Give --export=<file> or --import=<file>.');

            return Command::INVALID;
        }
        try {
            $profile = $this->privacy->dedupeProfiles(Coerce::str($input->getArgument('profile')))[0];
            if (is_string($export)) {
                $tenant = $input->getOption('tenant');
                $tenantKey = is_string($tenant) ? $this->privacy->tenantKey($profile, $tenant) : null;
                $out = $export === '-' ? \STDOUT : @fopen($export, 'xb');
                if ($out === false) {
                    $io->error(sprintf('Cannot create %s (it must not exist yet).', $export));

                    return Command::FAILURE;
                }
                $count = $this->privacy->export($profile, $tenantKey, $out);
                if ($export !== '-') {
                    fclose($out);
                    $io->success(sprintf('%d entr%s written to %s. Keep it with your erasure register, outside the database; import it after every restore.', $count, $count === 1 ? 'y' : 'ies', $export));
                }

                return Command::SUCCESS;
            }
            $contents = is_file($import) ? file_get_contents($import) : false;
            if ($contents === false) {
                $io->error(sprintf('Cannot read %s.', $import));

                return Command::FAILURE;
            }
            $result = $this->privacy->import($profile, $contents, 'system:' . self::NAME);
        } catch (InvalidArgumentException|FuzzphonyException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        $io->success(sprintf('%d entries read, %d listed again, %d restored key(s) erased again. Then re-run the application\'s erasure replay and fuzzphony:linkage:dedupe.', $result['entries'], $result['listed'], $result['keys']));

        return Command::SUCCESS;
    }
}
