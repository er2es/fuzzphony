<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Exception\SearchRefused;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Privacy\ErasureOptions;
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
 * @internal (experimental) The fuzzphony:linkage:forget console command: erases keys from a profile's linkage (GDPR erasure or objection),
 * takes keys off the block list (--undo), or offboards a whole tenant (--offboard). Runs as system: the audit rows name
 * `system:fuzzphony:linkage:forget` via `command`. Prints counts per table, never a key or a value.
 */
#[AsCommand(name: self::NAME, description: '(experimental) Erase keys from record linkage (GDPR erasure or objection); --offboard offboards a tenant')]
final class LinkageForgetCommand extends Command
{
    use ConsoleVocabulary;

    public const string NAME = 'fuzzphony:linkage:forget';

    public function __construct(
        private readonly Linker $linker,
        private readonly LinkagePrivacy $privacy,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('profile', InputArgument::REQUIRED, 'Linkage profile name (with dedupe)')
            ->addArgument('keys', InputArgument::IS_ARRAY, 'The keys to erase (a composite key encoded)')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'The tenant (a tenant-scoped index needs it)')
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'erasure or objection', 'erasure')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print what would be deleted; change nothing')
            ->addOption('undo', null, InputOption::VALUE_NONE, 'Take the keys off the block list (a mistaken objection only)')
            ->addOption('offboard', null, InputOption::VALUE_NONE, 'Offboard the tenant: delete every linkage row of it (with --tenant on a tenant-scoped index)')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Alias of --offboard')
            ->addOption('yes', null, InputOption::VALUE_NONE, 'With --offboard: really delete (without it --offboard is a dry run that prints what would go)')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output: text (default) or json (the counts)', 'text')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Alias of --format=json');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $json = self::wantsJson($input, $output); // validated before anything is changed
        $io = new SymfonyStyle($input, $output);
        $keys = array_map(Coerce::str(...), array_values((array) $input->getArgument('keys')));
        $all = $input->getOption('offboard') === true || $input->getOption('all') === true;
        $undo = $input->getOption('undo') === true;
        $dry = $input->getOption('dry-run') === true;
        // offboarding deletes every linkage row of the tenant (of the whole profile on an index without tenants), human decisions
        // included: a dry run unless confirmed with --yes
        $unconfirmed = $all && $input->getOption('yes') !== true;
        $dry = $dry || $unconfirmed;
        $tenant = $input->getOption('tenant');
        $tenant = is_string($tenant) ? $tenant : null;
        $reason = Coerce::str($input->getOption('reason'));
        if ($all === ($keys !== []) || ($all && $undo) || !in_array($reason, ['erasure', 'objection'], true)) {
            $io->error('Give the keys to erase, or --offboard (not both; --undo takes keys); --reason is erasure or objection.');

            return Command::INVALID;
        }
        $results = [];
        try {
            $name = Coerce::str($input->getArgument('profile'));
            if ($all) {
                $profile = $this->privacy->dedupeProfiles($name)[0];
                $counts = $this->privacy->erasure($profile, $this->privacy->tenantKey($profile, $tenant))->offboard('system:' . self::NAME, 'command', $dry);
                $results[] = ['offboarded' => true, 'dry_run' => $dry] + $counts;
            } else {
                $query = $this->linker->profile($name)->asSystem()->unlogged()->viaCommand(self::NAME);
                $query = $tenant === null ? $query : $query->forTenant($tenant);
                // --undo is an operator action on the admin connection (the worker role may not delete block list entries)
                $erasure = $undo ? $this->privacy->erasure($profile = $this->privacy->dedupeProfiles($name)[0], $this->privacy->tenantKey($profile, $tenant)) : null;
                foreach ($keys as $key) {
                    $results[] = $erasure !== null ? ['unlisted' => $erasure->unforget($key, 'system:' . self::NAME, 'command')] : $query->forget($key, $reason === 'objection' ? 'objection' : 'erasure', new ErasureOptions($dry))->toArray();
                }
            }
        } catch (InvalidArgumentException|SearchRefused $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        if ($json) {
            $output->writeln(json_encode($results, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT));

            return Command::SUCCESS;
        }
        foreach ($results as $i => $result) {
            $parts = [];
            foreach ($result as $what => $value) {
                $parts[] = sprintf('%s: %s', str_replace('_', ' ', $what), is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value);
            }
            $io->writeln(sprintf('%s #%d: %s', $all ? 'tenant' : 'key', $i + 1, implode(', ', $parts)));
        }
        $io->success(match (true) {
            $unconfirmed => sprintf('Dry run: nothing was changed. This deletes every linkage row of %s, every human decision included: run again with --yes to do it.', $tenant === null ? 'the profile (its index has no tenants)' : 'the tenant'),
            $dry => 'Dry run: nothing was changed.',
            $undo => 'Done: the keys are off the block list (nothing that was deleted comes back).',
            default => 'Done. Delete the source rows in the application (its own erasure process): the doctor counts listed keys still indexed.',
        });

        return Command::SUCCESS;
    }
}
