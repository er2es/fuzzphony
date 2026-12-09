<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Linker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal (experimental) fuzzphony:linkage:golden: the golden record of the cluster a row is in (`dedupe.golden`), with the provenance of every field;
 * with `--override=FIELD` the row's value wins that field from then on (an audit-logged manual override). An operator tool: it runs as system on the
 * admin connection, so it shows every field (the PHP API shows a restricted viewer only the fields it may see).
 */
#[AsCommand(name: 'fuzzphony:linkage:golden', description: '(experimental) The golden record of a row\'s cluster: the surviving value per field and where it comes from')]
final class LinkageGoldenCommand extends Command
{
    use ConsoleVocabulary;

    public const string NAME = 'fuzzphony:linkage:golden';

    public function __construct(private readonly Linker $linker)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('profile', InputArgument::REQUIRED, 'Linkage profile name (with dedupe.golden: true)')
            ->addArgument('key', InputArgument::OPTIONAL, 'The key of a member row (a composite key encoded); not needed with --cluster')
            ->addOption('cluster', null, InputOption::VALUE_REQUIRED, 'Look the golden record up by cluster id instead of a member key')
            ->addOption('clear-override', null, InputOption::VALUE_REQUIRED, 'Clear the manual override of the given field of the row\'s cluster (audit-logged)')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'The tenant (a tenant-scoped index needs it)')
            ->addOption('field', 'f', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only this field (repeatable)')
            ->addOption('override', null, InputOption::VALUE_REQUIRED, 'Make this row\'s value win the given field (a manual override, audit-logged)')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output: text (default) or json (the golden record)', 'text')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Alias of --format=json');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $tenant = $input->getOption('tenant');
        $override = $input->getOption('override');
        $keyArg = $input->getArgument('key');
        $cluster = $input->getOption('cluster');
        $clear = $input->getOption('clear-override');
        if (is_string($cluster) && (!ctype_digit($cluster) || $keyArg !== null || is_string($override) || is_string($clear))) {
            $io->error('--cluster takes a cluster id (digits) and replaces the key; it cannot be combined with a key, --override or --clear-override.');

            return Command::FAILURE;
        }
        if (!is_string($cluster) && $keyArg === null) {
            $io->error('Give the key of a member row, or --cluster=ID.');

            return Command::FAILURE;
        }
        $key = Coerce::str($keyArg);
        $fields = array_values(array_map(Coerce::str(...), (array) $input->getOption('field')));
        try {
            $query = $this->linker->profile(Coerce::str($input->getArgument('profile')))->asSystem()->unlogged()->viaCommand(self::NAME);
            $query = is_string($tenant) ? $query->forTenant($tenant) : $query;
            if (is_string($override)) {
                $changed = $query->overrideGolden($key, $override);
                $io->success($changed ? sprintf('The value of row %s now wins "%s".', OutputFormatter::escape($key), OutputFormatter::escape($override)) : 'Nothing changed: it already wins.');
            }
            if (is_string($clear)) {
                $cleared = $query->clearGoldenOverride($key, $clear);
                $io->success($cleared ? sprintf('The override of "%s" is cleared; the survivorship rules decide it again.', OutputFormatter::escape($clear)) : 'Nothing changed: the field had no override.');
            }
            $golden = is_string($cluster) ? $query->goldenOfCluster((int) $cluster, $fields === [] ? null : $fields) : $query->golden($key, $fields === [] ? null : $fields);
        } catch (\InvalidArgumentException|FuzzphonyException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        if ($golden === null) {
            $io->writeln('The row is in no cluster of the last completed run.');

            return Command::SUCCESS;
        }
        if (self::wantsJson($input, $output)) {
            $output->writeln(json_encode($golden, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));

            return Command::SUCCESS;
        }
        $io->writeln(sprintf('Cluster %d, %d members', $golden->clusterId, $golden->size));
        $io->table(['field', 'value', 'from', 'rule', 'candidates', 'at'], array_map(
            static fn(string $name, $f): array => [$name, OutputFormatter::escape((string) $f->value), OutputFormatter::escape((string) $f->sourceKey), $f->rule, $f->candidates, $f->at ?? '-'],
            array_keys($golden->fields),
            array_values($golden->fields),
        ));

        return Command::SUCCESS;
    }
}
