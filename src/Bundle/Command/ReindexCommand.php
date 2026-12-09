<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Definition\IndexSource;
use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Exception\InvalidArgument;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Observability\MetricsCollector;
use Fuzzphony\Core\Observability\NullMetricsCollector;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Core\Support\ErrorSummary;
use Fuzzphony\Core\Sync\ReindexOptions;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;

/** @internal The fuzzphony:reindex console command; its CLI is public, the class is not. */
#[AsCommand(name: 'fuzzphony:reindex', description: 'Rebuild index documents from the source in resumable batches')]
final class ReindexCommand extends Command
{
    public function __construct(
        private readonly Fuzzphony $fuzzphony,
        private readonly MetricsCollector $metrics = new NullMetricsCollector(),
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('index', InputArgument::OPTIONAL, 'Only this index (default: all)')
            ->addOption('batch', 'b', InputOption::VALUE_REQUIRED, 'Documents per batch', '5000')
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Resume after this id (printed while running)')
            ->addOption('in-place', null, InputOption::VALUE_NONE, 'Write the live index directly: no second copy on disk, but searches see a mix of old and new documents while it runs')
            ->addOption('no-prune', null, InputOption::VALUE_NONE, 'Do not remove indexed documents this session cannot see in the source (row-level security, search_path)')
            ->addOption('prune-empty', null, InputOption::VALUE_NONE, 'Prune even when the source returns no row at all (wipes the whole index)')
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'A multi-source index: rebuild only the rows of this source, in place (no second copy)')
            ->addOption('vocabulary', null, InputOption::VALUE_NONE, 'Rebuild only the vocabulary ("did you mean") from the documents already indexed; no document is written')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Skip the "--prune-empty" confirmation prompt (required in non-interactive runs)')
            ->addOption('yes', null, InputOption::VALUE_NONE, 'Same as --force (confirm the prompt)');
    }

    /** A composite key holds `|` (a shell pipe): quoted in a command the operator copies. */
    private static function arg(int|string $id, bool $composite): string
    {
        return $composite ? "'" . str_replace("'", "'\''", (string) $id) . "'" : (string) $id;
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($this->fuzzphony->registry()->all() === []) {
            (new SymfonyStyle($input, $output))->writeln(IndexArgument::NONE);

            return Command::SUCCESS;
        }
        $io = new SymfonyStyle($input, $output);
        $batch = max(1, Coerce::int($input->getOption('batch')));
        $from = $input->getOption('from');
        $noPrune = $input->getOption('no-prune') === true;
        $inPlace = $input->getOption('in-place') === true;
        $pruneEmpty = $input->getOption('prune-empty') === true;
        $vocabularyOnly = $input->getOption('vocabulary') === true;
        $source = $input->getOption('source');
        $source = is_string($source) && $source !== '' ? $source : null;
        // an in-place run resumes in place: a full run resumed from its id would continue a stale rebuild
        $again = ($inPlace ? '--in-place ' : '') . ($noPrune ? '--no-prune ' : '');

        if ($vocabularyOnly && ($noPrune || $inPlace || $pruneEmpty || $from !== null)) {
            $io->error('--vocabulary rebuilds only the vocabulary and writes no document: it cannot be combined with --from, --in-place, --no-prune or --prune-empty.');

            return Command::INVALID;
        }
        if ($source !== null && ($vocabularyOnly || $inPlace)) {
            $io->error('--source rebuilds one source in place by itself: it cannot be combined with --vocabulary or --in-place.');

            return Command::INVALID;
        }
        if ($pruneEmpty && !$this->confirmPruneEmpty($input, $io)) {
            return Command::FAILURE;
        }

        foreach (IndexArgument::resolve($this->fuzzphony, $input) as $index) {
            if ($source !== null && $index->sourceNamed($source) === null) {
                $io->writeln(sprintf('  <comment>"%s" has no source "%s"%s: skipped.</comment>', $index->name, $source, $index->isMultiSource() ? ' (its sources: ' . implode(', ', array_map(static fn(IndexSource $s): string => $s->name, $index->sources)) . ')' : ' (a single-source index)'));

                continue;
            }
            $io->section(sprintf('Reindexing "%s"%s', $index->name, $source !== null ? sprintf(' (source "%s")', $source) : ''));
            $started = microtime(true);
            if ($vocabularyOnly) {
                if (!$index->hasFuzzy()) {
                    $io->writeln('  <comment>No fuzzy field, so no vocabulary.</comment>');

                    continue;
                }
                try {
                    $words = $this->fuzzphony->rebuildVocabulary($index->name);
                } catch (FuzzphonyException $e) {
                    $io->writeln(sprintf('  <error>%s</error>', OutputFormatter::escape(ErrorSummary::forOperator($e))));

                    return Command::FAILURE;
                }
                $io->writeln(sprintf('  <info>%s words in the vocabulary, in %.1fs</info>', number_format($words), microtime(true) - $started));

                continue;
            }
            $compositeKey = $index->compositeKey();
            $composite = $compositeKey !== null;
            if (is_string($from) && $compositeKey !== null) {
                try {
                    $from = $compositeKey->canonical($from);
                } catch (InvalidArgument $e) {
                    $io->error(sprintf('--from for "%s": %s', $index->name, $e->getMessage()));

                    return Command::FAILURE;
                }
            }
            $lastId = is_string($from) ? $from : null;
            try {
                $result = $this->fuzzphony->reindex($index->name, new ReindexOptions(
                    batchSize: $batch,
                    resumeAfter: is_string($from) ? ($compositeKey !== null ? $from : $index->idType->cast($from)) : null,
                    prune: !$noPrune,
                    pruneEmpty: $pruneEmpty,
                    onBatch: static function (int $done, int|string $last) use ($io, $started, $again, &$lastId, $composite): void {
                        $lastId = $last;
                        $rate = $done / max(0.001, microtime(true) - $started);
                        $io->writeln(sprintf('  %s documents, %s/s, last id %s <comment>(resume: %s--from=%s)</comment>', number_format($done), number_format($rate), $last, $again, self::arg($last, $composite)));
                    },
                    inPlace: $inPlace,
                    source: $source,
                ));
            } catch (FuzzphonyException $e) {
                // a failed run keeps what it built (a full run: its rebuild), so resuming continues it
                $io->writeln(sprintf('  <error>%s</error>', OutputFormatter::escape(ErrorSummary::forOperator($e))));
                if ($lastId !== null) {
                    $io->writeln(sprintf('  Resume it: bin/console fuzzphony:reindex %s %s--from=%s', $index->name, $again, self::arg($lastId, $composite)));
                }

                return Command::FAILURE;
            }
            $io->writeln(sprintf('  <info>%s documents in %.1fs</info>', number_format($result->written), microtime(true) - $started));
            foreach ($result->perSource as $name => $count) {
                $this->metrics->increment('fuzzphony.reindex.documents', ['index' => $index->name, 'source' => $name], $count);
                $io->writeln(sprintf('  source "%s": %s documents', $name, number_format($count)));
            }
            if ($result->vocabulary !== null) {
                $io->writeln(sprintf('  %s words in the vocabulary ("did you mean")', number_format($result->vocabulary)));
            }
            if ($result->vocabularyError !== null) {
                $io->writeln(sprintf('  <comment>The documents are indexed, but the vocabulary could not be rebuilt: %s Run fuzzphony:reindex --vocabulary when that is fixed.</comment>', OutputFormatter::escape($result->vocabularyError)));
            }
            $io->writeln(match (true) {
                $result->swapped => '  Built next to the live index and swapped in: searches never saw a partial index, and documents the source no longer returns went with the old one.',
                $result->pruned !== null => sprintf('  %s orphaned document(s) removed (no longer in the source)', number_format($result->pruned)),
                $result->pruneSkippedEmptySource => '  <comment>The source returned no rows for this session, so nothing was pruned (row-level security or search_path? a TRUNCATE is handled by its trigger). Use --prune-empty to remove every indexed document anyway.</comment>',
                $noPrune => '  <comment>Pruning skipped (--no-prune).</comment>',
                default => '  <comment>Orphaned documents are only removed by a full run (without --from).</comment>',
            });
            if (!$result->swapped && !$inPlace && !$noPrune && !is_string($from) && !$result->pruneSkippedEmptySource) {
                $io->writeln('  <comment>Rebuilt in place: this role cannot build the index next to the live one (it needs CREATE on Fuzzphony\'s schema and ownership of the index table), or fuzzphony:schema --apply has not run since the upgrade.</comment>');
            }
        }
        $io->success('Done. Tip: run fuzzphony:doctor to verify coverage.');

        return Command::SUCCESS;
    }

    #[\Override]
    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('index')) {
            $suggestions->suggestValues(IndexArgument::names($this->fuzzphony));
        }
    }

    private function confirmPruneEmpty(InputInterface $input, SymfonyStyle $io): bool
    {
        if ($input->getOption('force') === true || $input->getOption('yes') === true) {
            return true;
        }

        $io->writeln('This will remove every indexed document of any index whose source returns no row this run (row-level security, search_path, or the source is genuinely empty); an index with at least one source row is pruned as usual.');

        if (!$input->isInteractive()) {
            $io->writeln('<error>Refusing to prune an empty source without confirmation: pass --force in non-interactive runs.</error>');

            return false;
        }

        return (bool) $io->askQuestion(new ConfirmationQuestion('Prune every document of an empty source? (yes/no) [no]:', false));
    }
}
