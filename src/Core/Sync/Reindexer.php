<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Sync;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Engine\Engine;
use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Exception\InvalidArgument;
use Fuzzphony\Core\Support\ErrorSummary;

/**
 * @internal Batched, resumable reindex using keyset pagination over source ids.
 *
 * A full run builds next to the live index through the engine (Engine::beginRebuild()) and swaps
 * the result in; the documents the source no longer returns (orphans) go with the old index. A
 * failed run (a failed swap included) keeps its rebuild and releases the engine's rebuild lock
 * (Engine::abortRebuild() with $keepShadow), so a run resumed after the last printed id continues
 * it, in this process or another. The run writes the live index in place instead, as before 0.5,
 * with ReindexOptions::$inPlace, with $prune = false (a swap would drop what this session cannot
 * see), and when the engine says so (a role that cannot build next to the live index, a caller
 * transaction, or a resumed run without a rebuild to continue). In place, each batch is an
 * idempotent upsert, a full run finally removes the orphans and a resumed run leaves them alone.
 * A full run with $inPlace first discards a rebuild a failed run left behind
 * (Engine::discardLeftoverRebuild(), no session lock), so a later --from cannot continue it.
 *
 * Either way, what is dropped is relative to what THIS session sees (see ReindexOptions). A full
 * run that found no source row keeps the live index unless ReindexOptions::$pruneEmpty is set: an
 * empty source is far more likely a visibility problem than intent.
 */
final readonly class Reindexer
{
    public function __construct(private Engine $engine) {}

    public function run(IndexDefinition $index, ReindexOptions $options): ReindexResult
    {
        $result = $this->documents($index, $options);

        // after a full run, or a resumed one that finished the rebuild and swapped it in; a resumed in-place run and an empty source leave it alone
        return $options->vocabulary && ($options->resumeAfter === null || $result->swapped) && !$result->pruneSkippedEmptySource ? $this->withVocabulary($index, $result) : $result;
    }

    private function documents(IndexDefinition $index, ReindexOptions $options): ReindexResult
    {
        if ($index->onlySource !== null) {
            return $this->sourceInPlace($index, $options);
        }
        $resumed = $options->resumeAfter !== null;
        if ($options->inPlace && !$resumed) {
            // after this run changes the live index, a resume must not continue a leftover rebuild
            $this->engine->discardLeftoverRebuild($index);
        }
        if ($options->inPlace || !$options->prune || !$this->engine->beginRebuild($index, $resumed, $options->resumeAfter)) {
            return $this->inPlace($index, $options);
        }
        try {
            [$written, $seen, $perSource] = $this->batches($index, $options, $this->engine->refreshShadow(...));
            if (!$resumed && $seen === 0 && !$options->pruneEmpty) {
                $this->engine->abortRebuild($index);

                return new ReindexResult($written, pruneSkippedEmptySource: true, perSource: $perSource);
            }
            $this->engine->finishRebuild($index);
        } catch (\Throwable $e) {
            try {
                $this->engine->abortRebuild($index, keepShadow: true);
            } catch (\Throwable) {
                // the first failure is the one to report
            }

            throw $e;
        }
        $this->engine->recordReindex($index);

        return new ReindexResult($written, swapped: true, perSource: $perSource);
    }

    /** The vocabulary after a full run: a failure is reported, it does not undo the documents. */
    private function withVocabulary(IndexDefinition $index, ReindexResult $result): ReindexResult
    {
        if (!$index->hasFuzzy()) {
            return $result;
        }
        try {
            return $result->withVocabulary($this->engine->rebuildVocabulary($index));
        } catch (FuzzphonyException $e) {
            return $result->withVocabulary(null, ErrorSummary::forOperator($e) . '.');
        }
    }

    /** Rebuilds only the vocabulary (Fuzzphony::rebuildVocabulary()), from the documents already indexed. */
    public function vocabulary(IndexDefinition $index): int
    {
        if (!$index->hasFuzzy()) {
            throw new InvalidArgument(sprintf('Index "%s" has no fuzzy field, so it has no vocabulary.', $index->name));
        }

        return $this->engine->rebuildVocabulary($index);
    }

    /**
     * Removes the vocabulary words no indexed document contains (Fuzzphony::pruneVocabulary()).
     *
     * @param list<string> $words
     */
    public function pruneVocabulary(IndexDefinition $index, array $words = []): int
    {
        if (!$index->hasFuzzy()) {
            throw new InvalidArgument(sprintf('Index "%s" has no fuzzy field, so it has no vocabulary.', $index->name));
        }

        return $this->engine->pruneVocabulary($index, $words);
    }

    /** One source is written in place, under the rebuild lock for the whole run: a second run or a schema apply is refused meanwhile. */
    private function sourceInPlace(IndexDefinition $index, ReindexOptions $options): ReindexResult
    {
        if ($options->inPlace && $options->resumeAfter === null) {
            $this->engine->discardLeftoverRebuild($index);
        }
        $this->engine->beginRebuild($index);
        try {
            return $this->inPlace($index, $options);
        } finally {
            $this->engine->abortRebuild($index, keepShadow: true);
        }
    }

    private function inPlace(IndexDefinition $index, ReindexOptions $options): ReindexResult
    {
        [$written, $seen, $perSource] = $this->batches($index, $options, $this->engine->refresh(...));
        if ($options->resumeAfter !== null || !$options->prune) {
            $result = new ReindexResult($written, perSource: $perSource);
        } elseif ($seen === 0 && !$options->pruneEmpty) {
            $result = new ReindexResult($written, pruneSkippedEmptySource: true, perSource: $perSource);
        } else {
            $result = new ReindexResult($written, $this->engine->pruneOrphans($index, $options->batchSize), perSource: $perSource);
        }
        // a resumed run covers part of the source; an empty one is likely a visibility problem (as for pruning)
        if ($index->onlySource === null && $options->resumeAfter === null && ($seen > 0 || $options->pruneEmpty)) {
            $this->engine->recordReindex($index);
        }

        return $result;
    }

    /**
     * @param \Closure(IndexDefinition, list<int|string>): int $refresh
     *
     * @return array{int, int, array<string, int>} documents written, source ids seen, the ids seen by source (multi-source index)
     */
    private function batches(IndexDefinition $index, ReindexOptions $options, \Closure $refresh): array
    {
        $written = 0;
        $seen = 0;
        $perSource = [];
        $after = $options->resumeAfter;
        do {
            $ids = $this->engine->sourceIds($index, $after, $options->batchSize);
            if ($ids === []) {
                break;
            }
            $seen += count($ids);
            if ($index->isMultiSource()) {
                foreach ($ids as $id) {
                    $kind = explode(':', (string) $id, 2)[0];
                    $perSource[$kind] = ($perSource[$kind] ?? 0) + 1;
                }
            }
            $written += $refresh($index, $ids);
            $after = $ids[array_key_last($ids)];
            if ($options->onBatch !== null) {
                ($options->onBatch)($written, $after);
            }
        } while (count($ids) === $options->batchSize);

        return [$written, $seen, $perSource];
    }
}
