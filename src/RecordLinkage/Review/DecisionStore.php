<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Review;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IdType;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidArgument;
use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Sql\Op;
use Fuzzphony\RecordLinkage\Active\ActiveQueries;
use Fuzzphony\RecordLinkage\Active\Label;
use Fuzzphony\RecordLinkage\Active\NextLabel;
use Fuzzphony\RecordLinkage\Active\NextLabels;
use Fuzzphony\RecordLinkage\Compare\Comparator as Working;
use Fuzzphony\RecordLinkage\Compare\Comparison;
use Fuzzphony\RecordLinkage\Dedupe\DedupeRun;
use Fuzzphony\RecordLinkage\Dedupe\Fingerprint;
use Fuzzphony\RecordLinkage\Dedupe\RowFingerprints;
use Fuzzphony\RecordLinkage\Definition\Dedupe;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Golden\GoldenStore;
use Fuzzphony\RecordLinkage\Incremental\Ledger;
use Fuzzphony\RecordLinkage\Privacy\Erasure;
use Fuzzphony\RecordLinkage\Privacy\Pepper;
use Fuzzphony\RecordLinkage\Privacy\SubjectAccess;
use Fuzzphony\RecordLinkage\Privacy\SubjectReport;
use Fuzzphony\RecordLinkage\Scoring\FieldComparison;
use Fuzzphony\RecordLinkage\Scoring\LevelCodec;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Store\LinkageTables;
use Fuzzphony\RecordLinkage\Store\PgArray;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;

/**
 * @internal (experimental) The reads and writes behind clusterOf(), reviewQueue(), decide() and undo() for ONE profile and tenant, after
 * the gate (the Linker builds it per call). Reads go through the application's connection (the search role: SELECT on __clusters,
 * __review and the weights), writes through the writer's (the worker or admin role: __decisions, __decision_log, the open pair in
 * __review). Everything is keyed by (tenant, key): a key of another tenant is the same "no such row" as a key that does not exist.
 *
 * A decision stores what the reviewer saw (levels, probability, weights version of the open pair, when there is one) and both rows'
 * fp_v1 at decide time (RowFingerprints, the run's own definition: a decision on unchanged rows is recognised as unchanged), takes the
 * open pair out of the queue, and appends one audit row (AuditChain) in the same transaction, under the per-(profile, tenant) mutation
 * lock the batch swap takes too. The same decision with the same note on unchanged rows changes nothing and logs nothing.
 */
final readonly class DecisionStore
{
    public const int MAX_LIMIT = 100;
    public const int MAX_NOTE = 500;
    public const int MAX_KEY_BYTES = 1024;
    /** Conflicting decisions listed at most (the doctor and the run stats count all). */
    public const int MAX_CONFLICTS = 20;
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    /** @param array<string, Working> $comparators field => working comparator, in profile order */
    public function __construct(
        private Connection $read,
        private Connection $write,
        private Names $names,
        private ProfileDefinition $profile,
        private Dedupe $dedupe,
        private IndexDefinition $index,
        private array $comparators,
        private RowFingerprints $fingerprints,
        private string $tenantKey,
        private Pepper $pepper = new Pepper(),
    ) {}

    /**
     * The canonical text of a key of the index: an int key as its digits, a uuid in lower case, a composite key canonical (its parts as
     * an array or encoded); the message names the index, never the value.
     *
     * @throws InvalidQuery
     */
    public static function key(IndexDefinition $index, mixed $key): string
    {
        $composite = $index->compositeKey();
        if ($composite !== null) {
            if (!is_string($key) && !is_array($key)) {
                throw new InvalidQuery(sprintf('A key of index "%s" is a composite key: give its parts as an array or its encoded string.', $index->name));
            }
            try {
                return $composite->canonical($key);
            } catch (InvalidArgument $e) {
                throw new InvalidQuery(sprintf('A key of index "%s": %s', $index->name, $e->getMessage()));
            }
        }
        $text = is_int($key) ? (string) $key : (is_string($key) ? $key : null);
        $valid = $text !== null && match ($index->idType) {
            IdType::Int => preg_match('/^-?[0-9]{1,19}\z/', $text) === 1 && filter_var($text, \FILTER_VALIDATE_INT) !== false,
            IdType::Uuid => preg_match(self::UUID, strtolower($text)) === 1,
            IdType::String => $text !== '' && strlen($text) <= self::MAX_KEY_BYTES && mb_check_encoding($text, 'UTF-8') && !str_contains($text, "\0"),
        };
        if (!$valid) {
            throw new InvalidQuery(sprintf('A key of index "%s" must be %s.', $index->name, match ($index->idType) {
                IdType::Int => 'an integer',
                IdType::Uuid => 'a UUID',
                IdType::String => sprintf('a non-empty UTF-8 string of at most %d bytes', self::MAX_KEY_BYTES),
            }));
        }
        \assert($text !== null);

        return match ($index->idType) {
            IdType::Int => (string) (int) $text,
            IdType::Uuid => strtolower($text),
            IdType::String => $text,
        };
    }

    /**
     * The explanation of a stored pair, rebuilt from its levels (one level index per compared field, in profile order) and the model of
     * its own weights version, for the visible fields only (a hidden comparator's level is never shown). A level the model does not know
     * (weights retrained with other levels) gives no explanation at all rather than a wrong one.
     *
     * @param array<string, Working> $comparators
     * @param list<int>              $levels
     * @param list<string>           $visible
     *
     * @return list<FieldComparison>
     */
    public static function explain(array $comparators, Model $model, array $levels, array $visible): array
    {
        $fields = [];
        $i = 0;
        foreach ($comparators as $field => $comparator) {
            $index = $levels[$i++] ?? null;
            if (!in_array($field, $visible, true)) {
                continue;
            }
            $level = $index === null ? null : ($comparator->levels()[$index] ?? null);
            if ($level === null) {
                return [];
            }
            try {
                $fields[] = $model->explain($field, new Comparison($level));
            } catch (InvalidDefinition) {
                return [];
            }
        }

        return $fields;
    }

    public function clusterOf(mixed $key): ?ClusterInfo
    {
        $rows = $this->read->fetchAll(
            sprintf('SELECT c.cluster_id, c.run_id, c.guard_cut, CAST(m.id AS text) AS id FROM %1$s c JOIN %1$s m ON m.tenant = c.tenant AND m.cluster_id = c.cluster_id WHERE c.tenant = :t AND c.id = %2$s ORDER BY m.id', $this->t('clusters'), $this->keyExpr('k')),
            ['t' => $this->tenantKey, 'k' => self::key($this->index, $key)],
        );
        if ($rows === []) {
            return null;
        }

        return new ClusterInfo(Coerce::int($rows[0]['cluster_id']), array_map(fn(array $r): int|string => $this->typed(Coerce::str($r['id'])), $rows), Coerce::int($rows[0]['run_id']), $rows[0]['guard_cut'] === true);
    }

    /**
     * The membership trail of a row of an incremental profile, oldest first (empty when it only ever was in batch clusters).
     *
     * @throws InvalidQuery a profile that is not incremental
     */
    public function why(mixed $key): MembershipTrail
    {
        if ($this->dedupe->incremental === null) {
            throw new InvalidQuery(sprintf('Linkage profile "%s" is not incremental: set `dedupe.incremental: true`.', $this->profile->name));
        }

        return new MembershipTrail(array_map(fn(array $r): MembershipStep => new MembershipStep(
            Coerce::int($r['seq']),
            Coerce::str($r['at']),
            Coerce::str($r['action']),
            $r['cluster_id'] === null ? null : Coerce::int($r['cluster_id']),
            Coerce::str($r['event']),
            $r['other'] === null ? null : $this->typed(Coerce::str($r['other'])),
            $r['probability'] === null ? null : Coerce::float($r['probability']),
            $r['weights_version'] === null ? null : Coerce::int($r['weights_version']),
            Coerce::str($r['origin']),
        ), $this->read->fetchAll(
            sprintf('SELECT seq, %s AS at, action, cluster_id, event, CAST(other AS text) AS other, probability, weights_version, origin FROM %s WHERE tenant = :t AND id = %s ORDER BY seq', sprintf(AuditChain::AT, 'at'), $this->t('membership_log'), $this->keyExpr('k')),
            ['t' => $this->tenantKey, 'k' => self::key($this->index, $key)],
        )));
    }

    /**
     * @param list<string> $visible the compared fields the viewer may see
     *
     * @throws InvalidQuery a limit outside 1..MAX_LIMIT, a cursor that is not one of ours
     */
    public function reviewQueue(int $limit, ?string $after, array $visible): ReviewPage
    {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidQuery(sprintf('The review queue limit must be between 1 and %d, got %d.', self::MAX_LIMIT, $limit));
        }
        $params = ['t' => $this->tenantKey, 'm' => $this->profile->thresholds->match];
        $where = '';
        if ($after !== null) {
            [$d, $a, $b] = $this->cursor($after);
            $where = sprintf(' WHERE (r.d, r.a, r.b) > (CAST(:d AS float8), %s, %s)', $this->keyExpr('la'), $this->keyExpr('lb'));
            $params += ['d' => $d, 'la' => $a, 'lb' => $b];
        }
        // the distance to the match threshold: the most uncertain pairs first; a suspended decision whose pair has no score first of all
        $rows = $this->read->fetchAll(sprintf(
            'SELECT CAST(r.a AS text) AS a, CAST(r.b AS text) AS b, r.probability, CAST(r.levels AS text) AS l, r.weights_version, r.run_id, r.guard_cut, r.previous, CAST(r.d AS text) AS d
             FROM (SELECT q.*, coalesce(abs(CAST(q.probability AS float8) - CAST(:m AS float8)), 0) AS d FROM %s q WHERE q.tenant = :t) r%s ORDER BY r.d, r.a, r.b LIMIT %d',
            $this->t('review'),
            $where,
            $limit + 1,
        ), $params);
        $next = null;
        if (count($rows) > $limit) {
            array_pop($rows);
            $last = $rows[$limit - 1];
            $next = rtrim(strtr(base64_encode(json_encode([Coerce::str($last['d']), Coerce::str($last['a']), Coerce::str($last['b'])], \JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        }
        $models = $this->models(array_values(array_unique(array_filter(array_map(static fn(array $r): ?int => $r['weights_version'] === null ? null : Coerce::int($r['weights_version']), $rows), static fn(?int $v): bool => $v !== null))));
        $pairs = [];
        foreach ($rows as $row) {
            $version = $row['weights_version'] === null ? null : Coerce::int($row['weights_version']);
            $levels = is_string($row['l']) ? self::levels($row['l']) : null;
            $model = $version === null ? null : ($models[$version] ?? null);
            $pairs[] = new ReviewPair(
                $this->typed(Coerce::str($row['a'])),
                $this->typed(Coerce::str($row['b'])),
                $row['probability'] === null ? null : Coerce::float($row['probability']),
                $model === null || $levels === null ? [] : self::explain($this->comparators, $model, $levels, $visible),
                Coerce::int($row['run_id']),
                $version,
                $row['guard_cut'] === true,
                is_string($row['previous']) ? ReviewDecision::tryFrom($row['previous']) : null,
            );
        }

        return new ReviewPage($pairs, $next);
    }

    /**
     * The next pairs worth a human label: undecided pairs of the last completed run near the match or review threshold, spread over different
     * comparator-level patterns (see NextLabels). Never a pair that has a decision.
     *
     * @param list<string> $visible the compared fields the viewer may see
     *
     * @return list<NextLabel>
     *
     * @throws InvalidQuery a limit outside 1..NextLabels::MAX_LIMIT
     */
    public function nextLabels(int $limit, array $visible): array
    {
        if ($limit < 1 || $limit > NextLabels::MAX_LIMIT) {
            throw new InvalidQuery(sprintf('The next-labels limit must be between 1 and %d, got %d.', NextLabels::MAX_LIMIT, $limit));
        }
        $match = $this->profile->thresholds->match;
        $review = $this->profile->thresholds->review;
        $picked = NextLabels::select(new ActiveQueries($this->read, $this->tables(), $this->tenantKey)->candidates($match, $review), $limit, $match, $review);
        $models = $this->models(array_values(array_unique(array_filter(array_map(static fn(array $c): ?int => $c['version'], $picked), static fn(?int $v): bool => $v !== null))));
        $out = [];
        foreach ($picked as $c) {
            $model = $c['version'] === null ? null : ($models[$c['version']] ?? null);
            $out[] = new NextLabel($this->typed($c['a']), $this->typed($c['b']), $c['p'], $c['reason'], $model === null ? [] : self::explain($this->comparators, $model, self::levels($c['levels']), $visible), $c['version']);
        }

        return $out;
    }

    /** The tenant key of this store ('' without a tenant). */
    public function tenantKey(): string
    {
        return $this->tenantKey;
    }

    /** @return list<Label> the decisions as training examples (levels and label only, no keys) */
    public function labels(): array
    {
        return new ActiveQueries($this->read, $this->tables(), $this->tenantKey)->labels();
    }

    /** @throws InvalidQuery a note PostgreSQL text cannot hold (invalid UTF-8, a NUL byte) */
    private static function assertText(?string $note): void
    {
        if ($note !== null && (!mb_check_encoding($note, 'UTF-8') || str_contains($note, "\0"))) {
            throw new InvalidQuery('A decision note must be valid UTF-8 text without a NUL byte.');
        }
    }

    /**
     * @throws InvalidQuery a key that is no row of the tenant, the same row twice, a note too long or notes switched off
     */
    public function decide(mixed $a, mixed $b, ReviewDecision $decision, ?string $note, string $actor, string $via): DecisionOutcome
    {
        $note = $note === null || trim($note) === '' ? null : trim($note);
        if ($note !== null && !$this->dedupe->notes) {
            throw new InvalidQuery(sprintf('Linkage profile "%s" stores no notes with its decisions (dedupe notes: false).', $this->profile->name));
        }
        self::assertText($note);
        if ($note !== null && mb_strlen($note) > self::MAX_NOTE) {
            throw new InvalidQuery(sprintf('A decision note is at most %d characters.', self::MAX_NOTE));
        }
        [$a, $b] = $this->pair($a, $b);

        return $this->write->transactional(function (Connection $c) use ($a, $b, $decision, $note, $actor, $via): DecisionOutcome {
            $this->lock($c);
            $fp = $c->fetchAll(
                sprintf("SELECT encode(fa.fp, 'hex') AS fa, encode(fb.fp, 'hex') AS fb FROM (SELECT 1) x LEFT JOIN LATERAL (%s) fa ON true LEFT JOIN LATERAL (%s) fb ON true", $this->fingerprints->sql($this->keyExpr('ka'), 'fa'), $this->fingerprints->sql($this->keyExpr('kb'), 'fb')),
                ['ka' => $a, 'kb' => $b] + $this->fingerprints->params('fa', $this->tenantKey) + $this->fingerprints->params('fb', $this->tenantKey),
            )[0];
            // an erased key is no row for linkage (whether the source row still exists or not): the same refusal, nothing to learn from it
            $erasure = $this->erasure();
            if (!is_string($fp['fa']) || !is_string($fp['fb']) || $erasure->listedIn($c, $a) || $erasure->listedIn($c, $b)) {
                throw new InvalidQuery(sprintf('A decision names two rows of index "%s"%s: a key given is not one of them.', $this->index->name, $this->tenantKey === '' ? '' : ' (of this tenant)'));
            }
            $existing = $this->existing($c, $a, $b);
            $previous = $existing === null ? null : ReviewDecision::from($existing['decision']);
            if ($existing !== null && $previous === $decision && $existing['note'] === $note && $existing['fa'] === $fp['fa'] && $existing['fb'] === $fp['fb']) {
                // unchanged, but a run that read the decisions before it was made may have put the pair back in the queue: take it out
                $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND a = %s AND b = %s', $this->t('review'), $this->keyExpr('a'), $this->keyExpr('b')), ['t' => $this->tenantKey, 'a' => $a, 'b' => $b]);

                return new DecisionOutcome($this->typed($a), $this->typed($b), $decision, $previous, false, $existing['id']);
            }
            $saw = $c->fetchAll(sprintf('SELECT probability, CAST(levels AS text) AS l, weights_version FROM %s WHERE tenant = :t AND a = %s AND b = %s', $this->t('review'), $this->keyExpr('a'), $this->keyExpr('b')), ['t' => $this->tenantKey, 'a' => $a, 'b' => $b])[0]
                ?? $c->fetchAll(sprintf("SELECT p.probability, CAST(p.levels AS text) AS l, p.weights_version FROM %s p WHERE p.tenant = :t AND p.a = %s AND p.b = %s AND p.run_id = (SELECT max(run_id) FROM %s WHERE tenant = :u AND status = 'done')", $this->t('pairs'), $this->keyExpr('a'), $this->keyExpr('b'), $this->t('runs')), ['t' => $this->tenantKey, 'u' => $this->tenantKey, 'a' => $a, 'b' => $b])[0]
                ?? ['probability' => null, 'l' => null, 'weights_version' => null];
            $id = Coerce::int($c->fetchValue(
                sprintf(
                    "INSERT INTO %s (tenant, a, b, decision, actor, note, levels, probability, weights_version, fp_a, fp_b, fp_version) VALUES (:t, %s, %s, :d, :actor, :note, CAST(:l AS smallint[]), CAST(:p AS real), CAST(:w AS int), decode(:fa, 'hex'), decode(:fb, 'hex'), %d)
                     ON CONFLICT (tenant, a, b) DO UPDATE SET decision = EXCLUDED.decision, actor = EXCLUDED.actor, decided_at = now(), note = EXCLUDED.note, levels = EXCLUDED.levels,
                       probability = EXCLUDED.probability, weights_version = EXCLUDED.weights_version, fp_a = EXCLUDED.fp_a, fp_b = EXCLUDED.fp_b, fp_version = EXCLUDED.fp_version RETURNING decision_id",
                    $this->t('decisions'),
                    $this->keyExpr('a'),
                    $this->keyExpr('b'),
                    Fingerprint::VERSION,
                ),
                [
                    't' => $this->tenantKey, 'a' => $a, 'b' => $b, 'd' => $decision->value, 'actor' => $actor, 'note' => $note,
                    'l' => is_string($saw['l']) ? $saw['l'] : null, 'p' => $saw['probability'] === null ? null : Coerce::float($saw['probability']),
                    'w' => $saw['weights_version'] === null ? null : Coerce::int($saw['weights_version']), 'fa' => $fp['fa'], 'fb' => $fp['fb'],
                ],
            ));
            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND a = %s AND b = %s', $this->t('review'), $this->keyExpr('a'), $this->keyExpr('b')), ['t' => $this->tenantKey, 'a' => $a, 'b' => $b]);
            $this->touch($c, $a, $b);
            AuditChain::append($c, $this->t('decision_log'), $this->dedupe->auditChain, $this->tenantKey, 'decide', $a, $b, $this->keyType(), $decision->value, $previous?->value, $id, $actor, $via, $note !== null);
            [$conflicts, $explanation] = $this->conflicts($c, $a, $b, $decision);

            return new DecisionOutcome($this->typed($a), $this->typed($b), $decision, $previous, true, $id, $conflicts, $explanation);
        });
    }

    /** Removes the pair's decision (the pair comes back to review with the next run when it is still in the review band). */
    public function undo(mixed $a, mixed $b, string $actor, string $via): DecisionOutcome
    {
        [$a, $b] = $this->pair($a, $b);

        return $this->write->transactional(function (Connection $c) use ($a, $b, $actor, $via): DecisionOutcome {
            $this->lock($c);
            $existing = $this->existing($c, $a, $b);
            if ($existing === null) {
                return new DecisionOutcome($this->typed($a), $this->typed($b), null, null, false);
            }
            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND a = %s AND b = %s', $this->t('decisions'), $this->keyExpr('a'), $this->keyExpr('b')), ['t' => $this->tenantKey, 'a' => $a, 'b' => $b]);
            $this->touch($c, $a, $b);
            AuditChain::append($c, $this->t('decision_log'), $this->dedupe->auditChain, $this->tenantKey, 'undo', $a, $b, $this->keyType(), null, $existing['decision'], $existing['id'], $actor, $via, false);

            return new DecisionOutcome($this->typed($a), $this->typed($b), null, ReviewDecision::from($existing['decision']), true, $existing['id']);
        });
    }

    /**
     * A bulk decision (or with $undo its reversal) on the pairs the conditions select: the open review pairs, or for an undo the pairs
     * already decided as $decision. A dry run ($apply false) reads and changes nothing. An applied call selects and decides under the
     * mutation lock in ONE transaction (all or nothing), every pair through decide() / undo(): the same audit row per pair, `via` marks
     * the bulk call, the note gets a "bulk" prefix. More pairs than $max are refused (never a silent subset).
     *
     * @param list<string> $visible the compared fields the viewer may see
     *
     * @throws InvalidQuery no probability bound, an unknown or hidden field, a note too long or not allowed, $max outside 1..$ceiling, more pairs than $max
     */
    public function decideWhere(BulkCriteria $criteria, ReviewDecision $decision, ?string $note, int $max, int $ceiling, bool $apply, bool $undo, array $visible, string $actor, string $via): BulkOutcome
    {
        $criteria->assertBounded();
        if ($max < 1 || $max > $ceiling) {
            // LinkQuery refuses it first; this is the second line for a direct caller
            throw new InvalidQuery(sprintf('A bulk decision covers at most %d pairs (--max between 1 and %d), got %d.', $ceiling, $ceiling, $max)); // @codeCoverageIgnore
        }
        $columns = [];
        foreach ($criteria->fields as [$field]) {
            $position = array_search($field, $this->profile->fields(), true);
            // an unknown field and a field the viewer may not see are the same refusal
            if ($position === false || !in_array($field, $visible, true)) {
                throw new InvalidQuery(sprintf('Bulk field condition: "%s" is not a compared field of linkage profile "%s" that you may see.', $field, $this->profile->name));
            }
            $columns[$field] = (int) $position;
        }
        $note = $note === null || trim($note) === '' ? null : trim($note);
        if ($note !== null && !$this->dedupe->notes) {
            throw new InvalidQuery(sprintf('Linkage profile "%s" stores no notes with its decisions (dedupe notes: false).', $this->profile->name));
        }
        self::assertText($note);
        if ($note !== null && mb_strlen($note) > self::MAX_NOTE - 6) {
            // LinkQuery refuses it first; this is the second line for a direct caller
            throw new InvalidQuery(sprintf('A bulk decision note is at most %d characters.', self::MAX_NOTE - 6)); // @codeCoverageIgnore
        }
        $stored = $this->dedupe->notes ? ($note === null ? 'bulk' : 'bulk: ' . $note) : null;
        if (!$apply) {
            return $this->bulkPreview($this->read, $criteria, $columns, $decision, $undo, $max, false);
        }

        return $this->write->transactional(function (Connection $c) use ($criteria, $columns, $decision, $undo, $max, $stored, $actor, $via): BulkOutcome {
            $this->lock($c);
            $preview = $this->bulkPreview($c, $criteria, $columns, $decision, $undo, $max, true);
            $changed = $skipped = $conflicts = 0;
            $after = null;
            do {
                $page = $this->bulkPairs($c, $criteria, $columns, $decision, $undo, $after, 200);
                foreach ($page as [$a, $b]) {
                    try {
                        $outcome = $undo ? $this->undo($a, $b, $actor, $via) : $this->decide($a, $b, $decision, $stored, $actor, $via);
                    } catch (InvalidQuery) {
                        ++$skipped; // a row gone or erased since the run: not part of the bulk, the rest goes on

                        continue;
                    }
                    $changed += $outcome->changed ? 1 : 0;
                    $conflicts += $outcome->conflicts === [] ? 0 : 1;
                }
                $after = $page === [] ? null : $page[array_key_last($page)];
            } while (count($page) === 200);

            return new BulkOutcome(true, $undo, $decision, $preview->selected, $preview->sample, $preview->minProbability, $preview->maxProbability, $changed, $skipped, $conflicts);
        });
    }

    /**
     * @param array<string, int> $columns field => position among the compared fields
     *
     * @throws InvalidQuery more pairs than $max when $strict
     */
    private function bulkPreview(Connection $c, BulkCriteria $criteria, array $columns, ReviewDecision $decision, bool $undo, int $max, bool $strict): BulkOutcome
    {
        $params = [];
        $from = $this->bulkFrom($criteria, $columns, $decision, $undo, $params);
        $stats = $c->fetchAll(sprintf('SELECT count(*) AS n, min(CAST(r.probability AS float8)) AS lo, max(CAST(r.probability AS float8)) AS hi %s', $from), $params)[0];
        $n = Coerce::int($stats['n']);
        if ($strict && $n > $max) {
            throw new InvalidQuery(sprintf('%d pairs match, more than --max %d: narrow the conditions or raise --max; nothing was decided.', $n, $max));
        }
        $params = [];
        $from = $this->bulkFrom($criteria, $columns, $decision, $undo, $params);
        $params['seed'] = (string) crc32($criteria->canonical() . $decision->value);
        $sample = array_map(fn(array $r): array => [$this->typed(Coerce::str($r['a'])), $this->typed(Coerce::str($r['b']))], $c->fetchAll(
            sprintf("SELECT CAST(r.a AS text) AS a, CAST(r.b AS text) AS b %s ORDER BY md5(CAST(r.a AS text) || ':' || CAST(r.b AS text) || :seed), r.a, r.b LIMIT 10", $from),
            $params,
        ));

        return new BulkOutcome(false, $undo, $decision, $n, $sample, $stats['lo'] === null ? null : Coerce::float($stats['lo']), $stats['hi'] === null ? null : Coerce::float($stats['hi']));
    }

    /**
     * One keyset page of the selection, in key order.
     *
     * @param array<string, int>         $columns
     * @param array{string, string}|null $after
     *
     * @return list<array{string, string}>
     */
    private function bulkPairs(Connection $c, BulkCriteria $criteria, array $columns, ReviewDecision $decision, bool $undo, ?array $after, int $limit): array
    {
        $params = [];
        $from = $this->bulkFrom($criteria, $columns, $decision, $undo, $params);
        if ($after !== null) {
            $from .= sprintf(' AND (r.a, r.b) > (%s, %s)', $this->keyExpr('la'), $this->keyExpr('lb'));
            $params += ['la' => $after[0], 'lb' => $after[1]];
        }

        return array_map(static fn(array $r): array => [Coerce::str($r['a']), Coerce::str($r['b'])], $c->fetchAll(
            sprintf('SELECT CAST(r.a AS text) AS a, CAST(r.b AS text) AS b %s ORDER BY r.a, r.b LIMIT %d', $from, $limit),
            $params,
        ));
    }

    /**
     * The FROM and WHERE of the selection, set-based: the tenant's open review pairs (or its decisions of the kind for an undo), the
     * probability bounds on the stored probability, the field relations on the two source rows' compared columns (only fields the
     * caller may see; a field is an index into the select, never SQL text). Every value is a bound parameter.
     *
     * @param array<string, int>         $columns
     * @param array<string, scalar|null> $params
     */
    private function bulkFrom(BulkCriteria $criteria, array $columns, ReviewDecision $decision, bool $undo, array &$params): string
    {
        $sql = sprintf('FROM %s r', $this->t($undo ? 'decisions' : 'review'));
        $params = ['t' => $this->tenantKey];
        if ($criteria->fields !== []) {
            foreach (['qa' => 'a', 'qb' => 'b'] as $prefix => $side) {
                $sql .= sprintf(
                    ' JOIN LATERAL (SELECT %s FROM %s s WHERE s.id = %s AND %s) %s ON true',
                    $this->fingerprints->select,
                    $this->names->sidecar($this->index),
                    $this->tables()->cast('r.' . $side),
                    $this->fingerprints->tenantCondition($prefix),
                    $prefix,
                );
                $params += array_diff_key($this->fingerprints->params($prefix, $this->tenantKey), [$prefix . '_fk' => 0]);
            }
        }
        $sql .= ' WHERE r.tenant = :t';
        if ($undo) {
            $sql .= ' AND r.decision = :dec';
            $params['dec'] = $decision->value;
        }
        $i = 0;
        foreach ($criteria->probability as [$op, $bounds]) {
            if ($op === 'between') {
                $sql .= sprintf(' AND CAST(r.probability AS real) BETWEEN CAST(:p%1$dl AS real) AND CAST(:p%1$dh AS real)', $i);
                $params['p' . $i . 'l'] = $bounds[0];
                $params['p' . $i . 'h'] = $bounds[1];
            } else {
                $sql .= sprintf(' AND CAST(r.probability AS real) %s CAST(:p%d AS real)', Op::fromSql($op)->sql(), $i);
                $params['p' . $i] = $bounds[0];
            }
            ++$i;
        }
        foreach ($criteria->fields as [$field, $relation]) {
            $col = 'c' . $columns[$field];
            $present = sprintf("(qa.%1\$s IS NOT NULL AND qa.%1\$s <> '' AND qb.%1\$s IS NOT NULL AND qb.%1\$s <> '')", $col);
            $sql .= ' AND ' . match ($relation) {
                'equal' => sprintf('%s AND qa.%s = qb.%s', $present, $col, $col),
                'different' => sprintf('%s AND qa.%s <> qb.%s', $present, $col, $col),
                default => $present,
            };
        }

        return $sql;
    }

    /** Erasure of this profile and tenant on the writer's connection (forget, unforget, the block list entry of a key). */
    public function erasure(): Erasure
    {
        return new Erasure($this->write, $this->names, $this->profile, $this->dedupe, $this->index, $this->fingerprints, $this->tenantKey, $this->pepper);
    }

    /** The golden record and its overrides of this profile and tenant (`dedupe.golden`); reads on the application's connection, overrides on the writer's. */
    public function golden(): GoldenStore
    {
        $golden = $this->dedupe->golden ?? throw new InvalidQuery(sprintf('Linkage profile "%s" has no golden record: add `golden: true` to its dedupe.', $this->profile->name));

        return new GoldenStore($this->read, $this->write, $this->names, $this->profile, $golden, $this->index, $this->fingerprints->tenant, $this->tenantKey, $this->t('decision_log'), $this->dedupe->auditChain);
    }

    /**
     * What linkage holds about one key (subject access), on the writer's connection (the audit log); level names of visible fields only.
     *
     * @param list<string> $visible
     */
    public function subject(mixed $key, array $visible): SubjectReport
    {
        $canonical = self::key($this->index, $key);
        $erasure = $this->erasure();

        return new SubjectAccess($this->write, $this->names, $this->profile, $this->index, $this->comparators, $this->tenantKey)->report($canonical, $this->clusterOf($canonical), $erasure->listed($canonical), $visible);
    }

    /**
     * Both keys canonical, in the order the table keeps them (a < b by the key column's own ordering).
     *
     * @return array{string, string}
     */
    private function pair(mixed $a, mixed $b): array
    {
        $a = self::key($this->index, $a);
        $b = self::key($this->index, $b);
        $order = $this->read->fetchAll(sprintf('SELECT %s < %s AS lt, %s = %s AS eq', $this->keyExpr('x'), $this->keyExpr('y'), $this->keyExpr('x2'), $this->keyExpr('y2')), ['x' => $a, 'y' => $b, 'x2' => $a, 'y2' => $b])[0];
        if ($order['eq'] === true) {
            throw new InvalidQuery('A decision names two different rows, got the same key twice.');
        }

        return $order['lt'] === true ? [$a, $b] : [$b, $a];
    }

    /** @return array{decision: 's'|'d', note: ?string, fa: ?string, fb: ?string, id: int}|null */
    private function existing(Connection $c, string $a, string $b): ?array
    {
        $row = $c->fetchAll(
            sprintf("SELECT decision, note, encode(fp_a, 'hex') AS fa, encode(fp_b, 'hex') AS fb, decision_id FROM %s WHERE tenant = :t AND a = %s AND b = %s FOR UPDATE", $this->t('decisions'), $this->keyExpr('a'), $this->keyExpr('b')),
            ['t' => $this->tenantKey, 'a' => $a, 'b' => $b],
        )[0] ?? null;

        return $row === null ? null : [
            'decision' => $row['decision'] === 's' ? 's' : 'd',
            'note' => is_string($row['note']) ? $row['note'] : null,
            'fa' => is_string($row['fa']) ? $row['fa'] : null,
            'fb' => is_string($row['fb']) ? $row['fb'] : null,
            'id' => Coerce::int($row['decision_id']),
        ];
    }

    /**
     * The decisions that oppose this one, and how the next run resolves them: "different" wins (ConstrainedMerge applies the "same"
     * decisions first and refuses any merge across a "different" one; a refused "same" decision is a conflict the run counts).
     *
     * @return array{list<array{int|string, int|string}>, ?string}
     */
    private function conflicts(Connection $c, string $a, string $b, ReviewDecision $decision): array
    {
        $component = array_map(static fn(array $r): string => Coerce::str($r['k']), $c->fetchAll(
            sprintf("WITH RECURSIVE c(k) AS (SELECT %s UNION SELECT CASE WHEN d.a = c.k THEN d.b ELSE d.a END FROM %s d JOIN c ON d.a = c.k OR d.b = c.k WHERE d.tenant = :t AND d.decision = 's') SELECT CAST(k AS text) AS k FROM c LIMIT 10001", $this->keyExpr('k'), $this->t('decisions')),
            ['k' => $a, 't' => $this->tenantKey],
        ));
        if ($decision === ReviewDecision::Different && !in_array($b, $component, true)) {
            return [[], null];
        }
        $rows = $c->fetchAll(
            sprintf('SELECT CAST(a AS text) AS a, CAST(b AS text) AS b FROM %s WHERE tenant = :t AND decision = :d AND CAST(a AS text) = ANY(CAST(:c AS text[])) AND CAST(b AS text) = ANY(CAST(:e AS text[])) ORDER BY a, b LIMIT %d', $this->t('decisions'), self::MAX_CONFLICTS),
            ['t' => $this->tenantKey, 'd' => $decision === ReviewDecision::Same ? 'd' : 's', 'c' => PgArray::of($component), 'e' => PgArray::of($component)],
        );
        if ($rows === []) {
            return [[], null];
        }
        $conflicts = array_map(fn(array $r): array => [$this->typed(Coerce::str($r['a'])), $this->typed(Coerce::str($r['b']))], $rows);

        return [$conflicts, $decision === ReviewDecision::Same
            ? sprintf('"different" wins: %d "different" decision(s) between the rows this "same" decision joins keep those rows apart at the next dedupe run, and a "same" decision of the chain is left out (the run counts it as a conflict).', count($conflicts))
            : 'this "different" decision wins: the two rows are joined by a chain of "same" decisions (listed); the next dedupe run keeps them apart and leaves out a "same" decision of the chain (the run counts it as a conflict).'];
    }

    /** Incremental linkage: both rows of a decision are processed again by the next cycle (the decision is an input of their cluster). */
    private function touch(Connection $c, string $a, string $b): void
    {
        if ($this->dedupe->incremental !== null) {
            Ledger::markDirty($c, $this->tables(), $this->tenantKey, [$a, $b]);
        }
    }

    private function lock(Connection $c): void
    {
        $c->fetchValue('SELECT pg_advisory_xact_lock(hashtextextended(:k, 0))', ['k' => DedupeRun::mutationLock($this->names, $this->profile->name, $this->tenantKey)]);
    }

    /**
     * @param list<int> $versions
     *
     * @return array<int, Model>
     */
    private function models(array $versions): array
    {
        if ($versions === []) {
            return [];
        }
        $models = [];
        foreach ($this->read->fetchAll(
            sprintf('SELECT version, CAST(params AS text) AS params FROM %s WHERE profile = :p AND tenant = :t AND version = ANY(CAST(:v AS int[]))', $this->names->linkageWeights()),
            ['p' => $this->profile->name, 't' => $this->tenantKey, 'v' => PgArray::of($versions)],
        ) as $row) {
            $models[Coerce::int($row['version'])] = WeightsStore::decode(Coerce::int($row['version']), Coerce::str($row['params']))->model;
        }

        return $models;
    }

    /** @return array{string, string, string} distance, a, b */
    private function cursor(string $after): array
    {
        $json = base64_decode(strtr($after, '-_', '+/'), true);
        $value = $json === false ? null : Coerce::json($json);
        if (!is_array($value) || count($value) !== 3 || !is_string($value[0] ?? null) || preg_match('/^[0-9]{1,3}(\.[0-9]{1,20})?(e[-+]?[0-9]{1,2})?\z/i', $value[0]) !== 1 || !is_string($value[1] ?? null) || !is_string($value[2] ?? null)) {
            throw new InvalidQuery('The review queue cursor is not one this queue gave.');
        }

        return [$value[0], self::key($this->index, $value[1]), self::key($this->index, $value[2])];
    }

    /** @return list<int> */
    private static function levels(string $literal): array
    {
        return LevelCodec::decode($literal);
    }

    private function tables(): LinkageTables
    {
        return new LinkageTables($this->names, $this->profile, $this->index);
    }

    private function t(string $object): string
    {
        return $this->tables()->t($object);
    }

    private function keyExpr(string $param): string
    {
        return $this->tables()->keyExpr($param);
    }

    private function keyType(): string
    {
        return $this->tables()->keyType();
    }

    private function typed(string $key): int|string
    {
        return $this->tables()->typed($key);
    }
}
