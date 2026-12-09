<?php

declare(strict_types=1);

namespace App\Service;

use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\RecordLinkage\Golden\GoldenRecord;
use Fuzzphony\RecordLinkage\Linker;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The golden record of the Clusters tab: the surviving value of every field of the open cluster with its source
 * (`LinkQuery::goldenOfCluster()`), the streamed export of every cluster (`goldenExport()`) and, only with DEMO_ALLOW_DECIDE=1,
 * clearing a manual override (`clearGoldenOverride()`). All as the demo's system actor.
 */
final readonly class GoldenDesk
{
    public function __construct(
        private Linker $linker,
        #[Autowire('%env(demoflag:DEMO_ALLOW_DECIDE)%')] private bool $decideAllowed = false,
        #[Autowire('%env(demoflag:DEMO_ALLOW_EXPORT)%')] private bool $exportAllowed = false,
    ) {}

    /** Whether the profile computes golden records at all (dedupe.golden), so that the panel can stay away from one that does not. */
    public function enabled(string $profile): bool
    {
        $dedupe = $this->linker->profiles()[$profile]->dedupe ?? null;

        return $dedupe !== null && $dedupe->golden !== null;
    }

    /** The golden record of the cluster, or null (no such cluster, or golden is off for the profile, or the call was refused). */
    public function of(string $profile, int $cluster): ?GoldenRecord
    {
        if (!$this->enabled($profile)) {
            return null;
        }
        try {
            return $this->linker->profile($profile)->asSystem()->unlogged()->goldenOfCluster($cluster);
        } catch (FuzzphonyException) {
            return null;
        }
    }

    /**
     * Every golden record (or the one of a cluster) as a stream of rows: the cluster id, its size, then per field the value, and the
     * source member and the rule in two more columns. Constant memory, whatever the register's size.
     *
     * @return \Generator<int, array<string, string|int|null>>
     */
    public function export(string $profile, ?int $cluster): \Generator
    {
        $query = $this->linker->profile($profile)->asSystem()->unlogged();
        if ($cluster !== null) {
            $one = $query->goldenOfCluster($cluster);
            if ($one !== null) {
                yield $this->flat($one);
            }

            return;
        }
        foreach ($query->goldenExport() as $record) {
            yield $this->flat($record);
        }
    }

    /** @return array<string, string|int|null> */
    private function flat(GoldenRecord $r): array
    {
        $row = ['cluster' => $r->clusterId, 'size' => $r->size];
        foreach ($r->fields as $name => $f) {
            $row[$name] = $f->value;
            $row[$name . '_source'] = $f->sourceKey;
            $row[$name . '_rule'] = $f->rule;
        }

        return $row;
    }

    /** The whole-register download (DEMO_ALLOW_EXPORT; off by default on a public bind). */
    public function exportAllowed(): bool
    {
        return $this->exportAllowed;
    }

    public function decideAllowed(): bool
    {
        return $this->decideAllowed;
    }

    /** Hands the field back to the survivorship rules (only with DEMO_ALLOW_DECIDE=1); `$source` is the member that holds the override. */
    public function clear(string $profile, int $source, string $field): bool
    {
        if (!$this->decideAllowed || !$this->enabled($profile)) {
            return false;
        }

        return $this->linker->profile($profile)->asSystem()->unlogged()->clearGoldenOverride($source, $field);
    }
}
