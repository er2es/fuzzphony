<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Doctor;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Inspection\CheckStatus;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Definition\Comparator;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Definition\ProfileValidator;
use Fuzzphony\RecordLinkage\Locale\GazetteerLoader;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Maintenance\RetrainJob;
use Fuzzphony\RecordLinkage\Privacy\LinkagePrivacy;
use Fuzzphony\RecordLinkage\Privacy\Pepper;
use Fuzzphony\RecordLinkage\Weights\Freshness;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;

/**
 * @internal (experimental) The record-linkage checks of fuzzphony:doctor, per profile on an index: the profile fits the index; the weights
 * table exists; trained weights are there (per tenant on a tenant-scoped index), fit the profile's comparators (else lookups are refused:
 * retrain), were trained on about as many rows as there are now (25 %), converged and kept no comparator at its priors; with dedupe, the
 * DedupeDoctor, DecisionDoctor and PrivacyDoctor checks.
 */
final readonly class LinkageDoctor
{
    public function __construct(
        private Fuzzphony $fuzzphony,
        private ProfileRegistry $profiles,
        private Connection $connection,
        private Names $names,
        /** the retention check (null: only the block list and restore checks) */
        private ?LinkagePrivacy $privacy = null,
        /** the sidecar row count above which a profile without a trigram index is warned about (docs/linkage.md, sizing) */
        private int $trigramRows = self::TRIGRAM_ROWS,
    ) {}

    /** Measured at 1M rows: the person lookup p95 is 211 ms without and 63 ms with the trigram index; the advice starts here. */
    public const int TRIGRAM_ROWS = 250_000;

    /** @return list<Check> */
    public function checks(IndexDefinition $index): array
    {
        $checks = [];
        $store = new WeightsStore($this->connection, $this->names);
        $exists = null;
        foreach ($this->profiles->all() as $profile) {
            if ($profile->index !== $index->name) {
                continue;
            }
            $name = sprintf('Linkage "%s"', $profile->name);
            $problems = ProfileValidator::problems($profile, $index, $this->profiles->localePaths(), array_keys($this->fuzzphony->registry()->all()));
            if ($problems !== []) {
                $checks[] = Check::error($name . ' profile', implode('; ', $problems), 'fix the profile (fuzzphony.linkage.profiles or its #[AsLinkProfile] class)');
                continue;
            }
            $checks[] = Check::ok($name . ' profile', 'fits the index');
            $exists ??= $store->exists();
            $places = $exists ? $this->gazetteer($profile, $store) : null;
            if ($places?->status === CheckStatus::Error) {
                $checks[] = $places; // a broken file would fail every check that loads the locale pack
                continue;
            }
            $checks[] = $exists
                ? $this->weights($profile, $index, $store)
                : Check::error($name . ' weights', 'the weights table is missing', 'run bin/console fuzzphony:schema --apply');
            if ($exists) {
                $auto = $this->lastAutoTrain($profile, $store);
                if ($auto !== null) {
                    $checks[] = $auto;
                }
            }
            if ($places !== null) {
                $checks[] = $places;
            }
            $size = $this->trigramSize($profile, $index);
            if ($size !== null) {
                $checks[] = $size;
            }
            array_push($checks, ...(new DedupeDoctor($this->connection, $this->names))->checks($profile));
            array_push($checks, ...(new IncrementalDoctor($this->connection, $this->names))->checks($profile));
            array_push($checks, ...(new GoldenDoctor($this->connection, $this->names))->checks($profile));
            if ($profile->dedupe !== null) {
                array_push($checks, ...(new DecisionDoctor($this->connection, $this->names, $this->privacy?->pepper() ?? new Pepper()))->checks($profile, $index, PackLoader::load($profile->locales, $this->profiles->localePaths(), $this->profiles->gazetteerPaths())));
                array_push($checks, ...(new PrivacyDoctor($this->connection, $this->names, $this->privacy, $this->privacy?->pepper() ?? new Pepper()))->checks($profile, $index));
            }
        }

        return $checks;
    }

    /** The place gazetteer (opt-in): files found, ambiguous names and orphan parents, and weights trained without this very gazetteer. Null when not configured or no place field. */
    private function gazetteer(ProfileDefinition $profile, WeightsStore $store): ?Check
    {
        $paths = $this->profiles->gazetteerPaths();
        $hasPlace = array_filter($profile->compare, static fn(object $spec): bool => $spec->type === Comparator::PLACE) !== [];
        if ($paths === [] || !$hasPlace) {
            return null;
        }
        $name = sprintf('Linkage "%s" gazetteer', $profile->name);
        try {
            $gazetteer = GazetteerLoader::load($paths, $profile->locales);
            $versions = $store->versions($profile->name);
        } catch (\JsonException|FuzzphonyException $e) {
            return Check::error($name, $e->getMessage(), 'fix the file (check it with fuzzphony:linkage:places:check <file>) or remove fuzzphony.linkage.gazetteer_paths');
        }
        if ($gazetteer === null) {
            return Check::warning($name, sprintf('no <locale>.places.csv found for %s in fuzzphony.linkage.gazetteer_paths: places compare as without a gazetteer', implode(', ', $profile->locales)), 'add the file or remove the path');
        }
        $fingerprint = $gazetteer->fingerprint();
        $untrained = array_filter($versions, static fn(array $v): bool => $v['active'] && ($v['stats']['gazetteer'] ?? null) !== $fingerprint);
        if ($untrained !== []) {
            return Check::warning($name, 'the active weights were trained without this gazetteer: the place levels now mean something else, the weights stay refused for the place field until you re-train', 'run bin/console fuzzphony:linkage:train ' . $profile->name);
        }
        if ($gazetteer->warnings !== []) {
            return Check::warning($name, sprintf('%d warning(s), first: %s', count($gazetteer->warnings), $gazetteer->warnings[0]), 'fix the data (fuzzphony:linkage:places:check <file> lists them all)');
        }

        return Check::ok($name, sprintf('%d row(s), %d name(s) loaded', $gazetteer->rows, $gazetteer->names()));
    }

    /** A profile that switched the trigram index off on a large (not tenant-scoped) index: its lookups slow down (the count stops at the limit). */
    private function trigramSize(ProfileDefinition $profile, IndexDefinition $index): ?Check
    {
        if ($profile->trigramIndex || $index->tenant !== null) {
            return null;
        }
        $rows = Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM (SELECT 1 FROM %s LIMIT %d) s', $this->names->sidecar($index), $this->trigramRows + 1)));
        if ($rows <= $this->trigramRows) {
            return null;
        }

        return Check::warning(sprintf('Linkage "%s" trigram index', $profile->name), sprintf('the index has more than %d rows and the profile has no trigram index (trigram_index: false): lookups get slower (about 3x at 1M rows)', $this->trigramRows), 'set trigram_index: true (or remove the line) and run bin/console fuzzphony:schema --apply');
    }

    private function weights(ProfileDefinition $profile, IndexDefinition $index, WeightsStore $store): Check
    {
        $name = sprintf('Linkage "%s" weights', $profile->name);
        $train = sprintf('run bin/console fuzzphony:linkage:train %s%s', $profile->name, $index->tenant === null ? '' : ' --all-tenants');
        try {
            $versions = $store->versions($profile->name);
        } catch (\JsonException|FuzzphonyException $e) {
            return Check::error($name, 'a stored weights row cannot be read (hand-edited?): ' . $e->getMessage(), $train . ' (retrain), or delete the row');
        }
        $active = array_values(array_filter($versions, static fn(array $v): bool => $v['active']));
        if ($active === []) {
            return Check::warning($name, 'not trained: lookups are refused (LinkageNotTrained)', $train);
        }
        $found = (new Freshness($this->fuzzphony, $this->profiles, $this->connection, $this->names))->assess($profile, $index, $versions);
        $stale = array_values($found->stale);
        $drift = array_values($found->drift);
        $unhealthy = array_values($found->unhealthy);
        $untrained = $found->untrained;
        $scope = static fn(array $list): string => count($active) === 1 ? '' : sprintf(' (%d of %d tenants)', count($list), count($active));
        if ($stale !== []) {
            return Check::error($name, sprintf('the profile changed since the training, lookups are refused%s: %s', $scope($stale), $stale[0]), $train . ' (retrain)');
        }
        if ($untrained !== []) {
            return Check::warning($name, sprintf('%d tenant(s) with rows have no trained weights: their lookups are refused', count($untrained)), $train);
        }
        if ($drift !== []) {
            return Check::warning($name, sprintf('the row count drifted more than %d %% since the training%s: %s', (int) (Freshness::DRIFT * 100), $scope($drift), $drift[0]), $train . ' (retrain)');
        }
        if ($unhealthy !== []) {
            return Check::warning($name, sprintf('the training was not clean%s: %s', $scope($unhealthy), $unhealthy[0]), 'look at fuzzphony:linkage:weights ' . $profile->name . ' --version=<n>, then train again (more --sample, --max-iterations)');
        }

        $terms = 0;
        foreach ($active as $v) {
            $counts = $v['stats']['frequent_values'] ?? [];
            $terms += is_array($counts) ? array_sum(array_map(static fn(mixed $n): int => is_int($n) ? $n : 0, $counts)) : 0;
        }

        return Check::ok($name, sprintf('%s; %d frequent value(s) stored (training.frequent_values)', count($active) === 1 ? sprintf('version %d active', $active[0]['version']) : sprintf('%d tenants trained', count($active)), $terms));
    }

    /** The worker's last retraining of the profile (any tenant), when there was one. */
    private function lastAutoTrain(ProfileDefinition $profile, WeightsStore $store): ?Check
    {
        try {
            $versions = $store->versions($profile->name);
        } catch (\JsonException|FuzzphonyException) {
            return null; // the weights check reports it
        }
        $last = null;
        foreach ($versions as $version) {
            if (($version['stats']['trigger'] ?? null) === RetrainJob::TRIGGER && ($last === null || $version['trained_at'] > $last['trained_at'])) {
                $last = $version;
            }
        }
        if ($last === null) {
            return null;
        }
        $name = sprintf('Linkage "%s" auto-retrain', $profile->name);
        $when = sprintf('last on %s: version %d%s', $last['trained_at'], $last['version'], $last['tenant'] === '' ? '' : ' (' . $last['tenant'] . ')');
        if (($last['stats']['converged'] ?? false) !== true) {
            return Check::warning($name, $when . ' was stored but not activated (EM did not converge)', 'train again by hand with more --max-iterations: fuzzphony:linkage:train ' . $profile->name);
        }

        return Check::ok($name, $when . ' activated');
    }
}
