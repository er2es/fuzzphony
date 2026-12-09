<?php

declare(strict_types=1);

namespace App\Service;

use App\Linkage\Tables;
use Doctrine\DBAL\Connection as Dbal;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Privacy\ErasureOptions;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The Privacy tab and the Linkage section of Doctor and Observability: subject report, erasure (only with DEMO_ALLOW_FORGET=1), the audit
 * chain and the status strip.
 */
final readonly class PrivacyDesk
{
    public function __construct(
        private Linker $linker,
        private Dbal $dbal,
        #[Autowire(service: 'app.linkage_cache')] private CacheItemPoolInterface $cache,
        private Tables $tables,
        private ConsoleRunner $console,
        private LinkageDoctor $doctor,
        #[Autowire('%env(demoflag:DEMO_ALLOW_FORGET)%')] private bool $forgetAllowed = false,
        /** @var array<string, mixed> */
        #[Autowire('%app.linkage.retention%')] private array $retention = [],
    ) {}


    public function forgetAllowed(): bool
    {
        return $this->forgetAllowed;
    }

    /**
     * The subject access report of a key (`LinkQuery::subjectReport()`): cluster, pairs, review pairs, decisions, audit rows and the block
     * list status. Keys and levels only.
     *
     * @return array<string, mixed>
     */
    public function subject(string $profile, int $key): array
    {
        return $this->linker->profile($profile)->asSystem()->unlogged()->subjectReport($key)->toArray();
    }

    /** @return array<string, mixed> what forget() deleted (or, as a dry run, would delete) per table; the real one only with DEMO_ALLOW_FORGET=1 */
    public function forget(string $profile, int $key, bool $dryRun): array
    {
        if (!$dryRun && !$this->forgetAllowed) {
            throw new \LogicException('Erasing is off in this demo (DEMO_ALLOW_FORGET=1 enables it).');
        }

        return $this->linker->profile($profile)->asSystem()->unlogged()->forget($key, 'erasure', new ErasureOptions($dryRun))->toArray();
    }

    /**
     * Real rows to try the privacy tab with: a clustered row, a row in an open review pair, a row with a decision.
     *
     * @return array<string, int>
     */
    public function privacyChips(string $profile): array
    {
        $out = [];
        $queries = [
            'clustered row' => ['clusters', "SELECT id FROM %1\$s WHERE tenant = '' AND cluster_id = (SELECT cluster_id FROM %1\$s WHERE tenant = '' GROUP BY cluster_id HAVING count(*) = 3 ORDER BY cluster_id LIMIT 1) ORDER BY id LIMIT 1"],
            'row in a review pair' => ['review', "SELECT a FROM %1\$s WHERE tenant = '' ORDER BY run_id, a, b LIMIT 1"],
            'row with a decision' => ['decisions', "SELECT a FROM %1\$s WHERE tenant = '' ORDER BY decided_at DESC LIMIT 1"],
        ];
        foreach ($queries as $label => [$object, $sql]) {
            $table = $this->tables->find($profile, $object);
            $id = $table === null ? false : $this->dbal->fetchOne(sprintf($sql, $table));
            if ($id !== false && $id !== null) {
                $out[$label] = (int) $id;
            }
        }

        return $out;
    }

    /**
     * The last audit rows (decisions, forgets, purges; the keys are empty after an erasure) and the library's own chain verification
     * (`fuzzphony:linkage:audit`, run in this process).
     *
     * @return array{rows: list<array<string, mixed>>, verdict: string, ok: bool}
     */
    public function audit(string $profile): array
    {
        $table = $this->tables->find($profile, 'decision_log');
        $item = $this->cache->getItem(sprintf('audit_%s_%d', $profile, $table === null ? 0 : (int) $this->dbal->fetchOne(sprintf("SELECT coalesce(max(seq), 0) FROM %s WHERE tenant = ''", $table)))); // the chain verification reads every row: once per 30 s and log state
        if ($item->isHit()) {
            /** @var array{rows: list<array<string, mixed>>, verdict: string, ok: bool} */
            return $item->get();
        }
        $rows = $table === null ? [] : $this->dbal->fetchAllAssociative(sprintf("SELECT seq, to_char(at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') AS at, action, a, b, decision, actor, via FROM %s WHERE tenant = '' ORDER BY seq DESC LIMIT 10", $table));
        [$code, $text] = $this->console->run(['command' => 'fuzzphony:linkage:audit', 'profile' => $profile]);
        $text = trim((string) preg_replace('/\s+/', ' ', $text));
        if (preg_match('/BROKEN at seq (\d+)/', $text, $m) === 1) {
            $verdict = 'broken at seq ' . $m[1];
        } elseif (preg_match('/(\d+) audit row\(s\) verified/', $text, $m) === 1) {
            $verdict = $m[1] === '0' ? 'OK (no rows yet)' : 'OK: ' . $m[1] . ' audit rows verified';
        } else {
            $verdict = 'not verified: ' . mb_substr($text, 0, 160);
        }

        $result = ['rows' => $rows, 'verdict' => $verdict, 'ok' => $code === 0];
        $item->set($result);
        $item->expiresAfter(30);
        $this->cache->save($item);

        return $result;
    }

    /**
     * The status strip: block list size, retention settings, the last purge and the privacy lines of `fuzzphony:doctor`.
     *
     * @return array{blocked: int, retention: array<string, mixed>, last_purge: string|null, checks: list<string>}
     */
    public function privacyStatus(string $profile): array
    {
        $erased = $this->tables->find($profile, 'erased');
        $log = $this->tables->find($profile, 'decision_log');
        $blocked = $erased === null ? 0 : (int) $this->dbal->fetchOne(sprintf("SELECT count(*) FROM %s WHERE tenant = ''", $erased));
        $purge = $log === null ? false : $this->dbal->fetchOne(sprintf("SELECT to_char(max(at) AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI') FROM %s WHERE tenant = '' AND action = 'purge'", $log));
        $checks = [];
        foreach ($this->doctor->lines() as $line) {
            if (preg_match('/(pepper|erasure|erased keys|retention|run-time tables|block list)/i', $line) === 1) {
                $checks[] = $line;
            }
        }

        return ['blocked' => $blocked, 'retention' => $this->retention, 'last_purge' => is_string($purge) ? $purge : null, 'checks' => $checks];
    }

    /**
     * The "Linkage" section of the Doctor and Observability pages: the doctor lines plus the audit chain verdict of each profile.
     * Empty where the linkage tables are missing (an old volume, DEMO_LINKAGE=0 before the first init): the pages then say so.
     *
     * @return array{lines: list<string>, audits: array<string, array{verdict: string, ok: bool}>}
     */
    public function doctorSection(): array
    {
        try {
            $audits = [];
            foreach (array_keys(Linkage::PROFILES) as $profile) {
                $a = $this->audit($profile);
                $audits[$profile] = ['verdict' => $a['verdict'], 'ok' => $a['ok']];
            }

            return ['lines' => $this->doctor->lines(), 'audits' => $audits];
        } catch (\Throwable) {
            return ['lines' => [], 'audits' => []];
        }
    }
}
