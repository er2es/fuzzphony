<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Exception\DedupeRefused;

/** @internal The run ledger of one dedupe run: opening, resuming, restarting and verifying a run in the `__runs` table, marking it failed. */
final readonly class RunLedger
{
    public function __construct(private RunContext $x) {}

    /** Opens a new run or resumes the unfinished one (refused without --resume / --restart, or after the weights or the rules changed). */
    public function open(): void
    {
        // a crash after a swap committed, before its run-time tables were dropped, leaves them: the next run drops them
        foreach ($this->x->connection->fetchAll(sprintf("SELECT run_id FROM %s WHERE tenant = :t AND status NOT IN ('running', 'failed') ORDER BY run_id DESC LIMIT 3", $this->x->t('runs')), ['t' => $this->x->tenantKey]) as $done) {
            $this->x->dropRuntime(Coerce::int($done['run_id']));
        }
        $open = $this->x->connection->fetchAll(
            sprintf("SELECT run_id, status, weights_version, CAST(cursor AS text) AS cursor, CAST(stats AS text) AS stats FROM %s WHERE tenant = :t AND status IN ('running', 'failed') ORDER BY run_id DESC LIMIT 1", $this->x->t('runs')),
            ['t' => $this->x->tenantKey],
        )[0] ?? null;
        if ($open !== null && $this->x->options->restart) {
            $this->abort(Coerce::int($open['run_id']));
            $open = null;
        }
        if ($open !== null && !$this->x->options->resume) {
            throw new DedupeRefused(sprintf('Linkage profile "%s"%s has an unfinished dedupe run #%d (%s): run again with --resume to continue it or --restart to discard it.', $this->x->profile->name, $this->x->tenantKey === '' ? '' : ' (this tenant)', Coerce::int($open['run_id']), Coerce::str($open['status'])));
        }
        $this->x->model = ($this->x->weights)();
        if ($open !== null) {
            if (Coerce::int($open['weights_version']) !== $this->x->model->version) {
                throw new DedupeRefused(sprintf('The active weights of linkage profile "%s" changed since dedupe run #%d started: run again with --restart.', $this->x->profile->name, Coerce::int($open['run_id'])));
            }
            $this->x->cursor = RunContext::decode(Coerce::str($open['cursor']));
            if (($this->x->cursor['rules'] ?? null) !== $this->x->rulesHash()) {
                throw new DedupeRefused(sprintf('The rules or thresholds of linkage profile "%s" changed since dedupe run #%d started: run again with --restart.', $this->x->profile->name, Coerce::int($open['run_id'])));
            }
            $this->x->run = Coerce::int($open['run_id']);
            $this->x->stats = RunContext::decode(Coerce::str($open['stats']));
            $this->x->connection->execute(sprintf("UPDATE %s SET status = 'running' WHERE tenant = :t AND run_id = :r", $this->x->t('runs')), ['t' => $this->x->tenantKey, 'r' => $this->x->run]);
            $this->verify();
        } else {
            $this->x->cursor = ['phase' => 'keys', 'last' => null, 'rows' => 0, 'keys' => 0, 'rules' => $this->x->rulesHash()];
            $this->x->run = Coerce::int($this->x->connection->fetchValue(
                sprintf("INSERT INTO %s (tenant, kind, weights_version, watermark, cursor) VALUES (:t, 'batch', :w, now() - make_interval(secs => %d), CAST(:c AS jsonb)) RETURNING run_id", $this->x->t('runs'), DedupeRun::WATERMARK_OVERLAP),
                ['t' => $this->x->tenantKey, 'w' => $this->x->model->version, 'c' => RunContext::encode($this->x->cursor)],
            ));
        }
    }

    public function failed(\Throwable $e): void
    {
        // the cursor of the last committed batch stays: --resume continues from there; no message text (it could quote a value)
        $this->x->stats['error'] = $e::class;
        $this->x->connection->execute(sprintf("UPDATE %s SET status = 'failed', stats = CAST(:s AS jsonb) WHERE tenant = :t AND run_id = :r", $this->x->t('runs')), ['s' => RunContext::encode($this->x->stats), 't' => $this->x->tenantKey, 'r' => $this->x->run]);
    }

    /** After a crash the UNLOGGED tables are empty: a phase whose input is gone (row count differs from the cursor) is redone. */
    private function verify(): void
    {
        $phase = $this->x->cursor['phase'];
        // (the key phase too: a crash in it empties the keys written so far, and continuing from the cursor would silently lose them)
        if (in_array($phase, ['keys', 'pairs', 'score', 'cluster', 'swap'], true) && $this->x->count($this->x->t('keys_' . $this->x->run)) !== Coerce::int($this->x->cursor['keys'] ?? 0)) {
            $this->x->cursor = ['phase' => 'keys', 'last' => null, 'rows' => 0, 'keys' => 0, 'rules' => $this->x->rulesHash()];
        } elseif ($phase === 'score' && $this->x->count($this->x->t('cand_' . $this->x->run)) !== Coerce::int($this->x->cursor['cand'] ?? 0)) {
            $this->x->cursor['phase'] = 'pairs';
        } elseif (in_array($phase, ['score', 'cluster', 'swap'], true) && $this->x->count($this->x->t('veto_' . $this->x->run)) !== $this->expectedVetoes()) {
            $this->x->cursor['phase'] = 'score'; // the vetoes are gone: score again from the first pair (the candidates are intact, checked above)
            $this->x->resetScoring();
            $this->x->dropParts();
        } elseif ($phase === 'swap') {
            // its tables are UNLOGGED too; clustering is cheap and deterministic (a crash between the cluster save and the swap, not reproducible in a test)
            $this->x->cursor['phase'] = 'cluster'; // @codeCoverageIgnore
        }
    }

    /** The vetoes the run's committed batches hold: the cursor's count, or the sum over the score partitions of a parallel scoring. */
    private function expectedVetoes(): int
    {
        return $this->x->count($this->x->t('parts_' . $this->x->run)) >= 0 ? $this->x->partsSum('vetoed') : Coerce::int($this->x->cursor['vetoed'] ?? 0);
    }

    private function abort(int $run): void
    {
        $this->x->connection->transactional(function (Connection $c) use ($run): void {
            $this->x->clearRun($c, $run);
            $c->execute(sprintf("UPDATE %s SET status = 'aborted', finished_at = now(), cursor = '{}' WHERE tenant = :t AND run_id = :r", $this->x->t('runs')), ['t' => $this->x->tenantKey, 'r' => $run]);
        });
        $this->x->dropRuntime($run);
    }
}
