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
 * @internal (experimental) The fuzzphony:linkage:audit console command: verifies the hash chain of a profile's decision audit log
 * (every row of the tenant), prints the anchor (the newest row's number and hash, to keep outside the database) or checks one.
 */
#[AsCommand(name: self::NAME, description: '(experimental) Verify the decision audit chain of a profile, print or check its anchor')]
final class LinkageAuditCommand extends Command
{
    public const string NAME = 'fuzzphony:linkage:audit';

    public function __construct(private readonly LinkagePrivacy $privacy)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('profile', InputArgument::REQUIRED, 'Linkage profile name (with dedupe)')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'The tenant (a tenant-scoped index needs it)')
            ->addOption('verify', null, InputOption::VALUE_NONE, 'Verify the whole chain (the default)')
            ->addOption('anchor', null, InputOption::VALUE_NONE, 'Print the anchor: the newest row\'s seq and hash')
            ->addOption('check-anchor', null, InputOption::VALUE_REQUIRED, 'Check an anchor kept elsewhere ("<seq>:<hash>"): the row is still there with that hash');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $tenant = $input->getOption('tenant');
        try {
            $profile = $this->privacy->dedupeProfiles(Coerce::str($input->getArgument('profile')))[0];
            $tenantKey = $this->privacy->tenantKey($profile, is_string($tenant) ? $tenant : null);
            if ($input->getOption('anchor') === true) {
                $anchor = $this->privacy->anchor($profile, $tenantKey);
                if ($anchor === null || $anchor['hash'] === null) {
                    $io->warning('No chained audit row yet.');

                    return Command::SUCCESS;
                }
                $output->writeln(sprintf('%d:%s', $anchor['seq'], $anchor['hash']));

                return Command::SUCCESS;
            }
            $check = $input->getOption('check-anchor');
            if (is_string($check)) {
                if (preg_match('/^([0-9]{1,19}):([0-9a-fA-F]{64})\z/', $check, $m) !== 1) {
                    $io->error('An anchor is "<seq>:<hash>" as --anchor printed it.');

                    return Command::INVALID;
                }
                if (!$this->privacy->anchorHolds($profile, $tenantKey, (int) $m[1], $m[2])) {
                    $io->error(sprintf('The anchor does not hold: audit row %s is gone or has another hash (rows were deleted or rewritten).', $m[1]));

                    return Command::FAILURE;
                }
            }
            $result = $this->privacy->verifyAudit($profile, $tenantKey);
        } catch (InvalidArgumentException|FuzzphonyException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        if ($result['broken'] !== null) {
            $io->error(sprintf('The audit chain is BROKEN at seq %d (%d row(s) verified before it): compare with your backups and anchors.', $result['broken'], $result['checked'] - 1));

            return Command::FAILURE;
        }
        $io->success(sprintf('%d audit row(s) verified%s%s.', $result['checked'], $result['unchained'] > 0 ? sprintf(', %d without a hash', $result['unchained']) : '', is_string($check) ? '; the anchor holds' : ''));

        return Command::SUCCESS;
    }
}
