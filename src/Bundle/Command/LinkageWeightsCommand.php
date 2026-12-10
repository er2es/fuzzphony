<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Definition\ProfileValidator;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Training\Trainer;
use Fuzzphony\RecordLinkage\Weights\Weights;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** @internal (experimental) The fuzzphony:linkage:weights console command: the stored weights versions, one version's m/u table, activation (rollback). */
#[AsCommand(name: 'fuzzphony:linkage:weights', description: '(experimental) Show the stored weights versions of a linkage profile, or activate one (rollback)')]
final class LinkageWeightsCommand extends Command
{
    public function __construct(
        private readonly WeightsStore $store,
        private readonly Trainer $trainer,
        private readonly ProfileRegistry $profiles,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('profile', InputArgument::REQUIRED, 'Linkage profile name')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Only this tenant (needed by --activate on a tenant-scoped index)')
            ->addOption('version', null, InputOption::VALUE_REQUIRED, 'Show this version\'s m/u table')
            ->addOption('activate', null, InputOption::VALUE_REQUIRED, 'Make this version the active one')
            ->addOption('force', null, InputOption::VALUE_NONE, 'With --activate: also a version trained for other comparators (its lookups are refused) or one that did not converge');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $profile = Coerce::str($input->getArgument('profile'));
        $tenant = $input->getOption('tenant');
        $version = $input->getOption('version');
        $activate = $input->getOption('activate');
        foreach (['version' => $version, 'activate' => $activate] as $option => $value) {
            if ($value !== null && (!is_string($value) || preg_match('/^\d+$/', $value) !== 1)) {
                $io->error(sprintf('--%s takes a version number.', $option));

                return Command::INVALID;
            }
        }
        try {
            $this->profiles->get($profile);
            $key = is_string($tenant) ? $this->trainer->tenantKey($profile, $tenant) : null;
            if (is_string($activate)) {
                $key ??= $this->trainer->tenantKey($profile, null);
                $problem = $input->getOption('force') === true ? null : $this->activationProblem($profile, $key, (int) $activate);
                if ($problem !== null) {
                    $io->error(sprintf('Version %d of profile "%s" was not activated: %s. Retrain, or give --force.', (int) $activate, $profile, $problem));

                    return Command::FAILURE;
                }
                $this->store->activate($profile, $key, (int) $activate);
                $io->success(sprintf('Version %d of profile "%s" is active.', (int) $activate, $profile));

                return Command::SUCCESS;
            }
            $versions = $this->store->versions($profile, $key, is_string($version) ? (int) $version : null);
        } catch (FuzzphonyException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        if ($versions === []) {
            $io->warning(sprintf('No stored weights%s: run bin/console fuzzphony:linkage:train %s', is_string($version) ? ' of that version' : '', $profile));

            return is_string($version) ? Command::FAILURE : Command::SUCCESS;
        }
        if (is_string($version)) {
            foreach ($versions as $each) {
                $io->section(sprintf('Version %d%s%s, trained %s on %d rows (seed %d), lambda %.4f', $each['version'], $each['tenant'] === '' ? '' : ' of tenant ' . $each['tenant'], $each['active'] ? ' (active)' : '', $each['trained_at'], $each['rows_at_train'], $each['seed'], $each['weights']->model->lambda));
                self::table($io, $each['weights']->model);
                $io->writeln(' ' . json_encode($each['stats'], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
            }

            return Command::SUCCESS;
        }
        $io->table(['Tenant', 'Version', 'Active', 'Trained at', 'Rows', 'Seed', 'Lambda', 'Converged', 'Kept at priors'], array_map(static fn(array $v): array => [
            $v['tenant'] === '' ? '-' : $v['tenant'],
            $v['version'],
            $v['active'] ? 'yes' : '',
            $v['trained_at'],
            $v['rows_at_train'],
            $v['seed'],
            sprintf('%.4f', $v['weights']->model->lambda),
            ($v['stats']['converged'] ?? false) === true ? 'yes' : 'no',
            is_array($v['stats']['fallbacks'] ?? null) ? implode(', ', array_map(strval(...), array_keys($v['stats']['fallbacks']))) : '',
        ], $versions));

        return Command::SUCCESS;
    }

    /** Why a stored version should not become active (null: it may): its comparators changed since, or EM did not converge. */
    private function activationProblem(string $name, string $key, int $version): ?string
    {
        $stored = $this->store->versions($name, $key, $version);
        if ($stored === []) {
            return null; // activate() reports the missing version
        }
        $profile = $this->profiles->get($name);
        $comparators = ComparatorFactory::build($profile, PackLoader::load($profile->locales, $this->profiles->localePaths(), $this->profiles->gazetteerPaths()));
        $problems = [...ProfileValidator::modelProblems($comparators, $stored[0]['weights']->model), ...ProfileValidator::hashProblems(Weights::hashes($profile, $comparators), $stored[0]['weights']->hashes)];
        if ($problems !== []) {
            return 'it was trained for other comparators, its lookups would be refused (' . $problems[0] . ')';
        }

        return ($stored[0]['stats']['converged'] ?? false) === true ? null : 'EM did not converge in that training';
    }

    /** The m/u table of a model: per field and level, m, u and the weight in bits; the frequent values per field. */
    public static function table(SymfonyStyle $io, Model $model): void
    {
        $rows = [];
        foreach ($model->params as $field => $levels) {
            foreach ($levels as $level => [$m, $u]) {
                $rows[] = [$field, $level, sprintf('%.4f', $m), sprintf('%.6f', $u), sprintf('%+.2f', log(max($m, Model::MIN) / max($u, Model::MIN), 2))];
                $field = '';
            }
        }
        $io->table(['Field', 'Level', 'm', 'u', 'Weight (bits)'], $rows);
        $frequent = array_filter(array_map(count(...), $model->freq), static fn(int $n): bool => $n > 0);
        if ($frequent !== []) {
            $io->writeln(' Frequent values (term-frequency adjusted): ' . implode(', ', array_map(static fn(string $f, int $n): string => sprintf('%s %d', $f, $n), array_keys($frequent), $frequent)));
        }
    }

    #[\Override]
    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('profile')) {
            $suggestions->suggestValues(array_keys($this->profiles->all()));
        }
    }
}
