<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Privacy;

use Fuzzphony\RecordLinkage\Review\ClusterInfo;

/**
 * @experimental Public, but without a BC promise until declared stable. What record linkage holds about one key (GDPR Art. 15/20,
 * spec 6.2): its block list entry, its cluster (member keys), its scored pairs of the last completed run and its review entries (the
 * other row's key, the probability and the agreement level per visible compared field, never a value), its decisions (who, when,
 * whether there is a note: a note may be about the other person, so it is not copied; read it before you disclose it) and its audit rows. Values of the subject's own row come from the application, not from linkage. Review the member and pair keys
 * before handing it out: a wrong merge lists another person's key.
 */
final readonly class SubjectReport implements \JsonSerializable
{
    /**
     * @param array{reason: string, at: string}|null                                                                                         $erased
     * @param list<array{other: int|string, probability: float, verdict: string, fields: array<string, string>, weights_version: int}>       $pairs
     * @param list<array{other: int|string, probability: ?float, fields: array<string, string>, guard_cut: bool, previous: ?string}>         $review
     * @param list<array{other: int|string, decision: string, decided_at: string, actor: string, has_note: bool}>                             $decisions
     * @param list<array{seq: int, at: string, action: string, other: int|string|null, decision: ?string, previous: ?string, actor: string, via: string, has_note: bool}> $audit
     *
     * @internal Built by the engine, not by application code.
     */
    public function __construct(
        public int|string $key,
        public string $profile,
        public ?array $erased,
        public ?ClusterInfo $cluster,
        public array $pairs,
        public array $review,
        public array $decisions,
        public array $audit,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key, 'profile' => $this->profile, 'erased' => $this->erased, 'cluster' => $this->cluster?->toArray(),
            'pairs' => $this->pairs, 'review' => $this->review, 'decisions' => $this->decisions, 'audit' => $this->audit,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
