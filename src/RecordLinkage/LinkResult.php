<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage;

/**
 * @experimental Public, but without a BC promise until declared stable. The answer of one lookup: the candidates (match and review, plus non-matches when asked; best first, then by
 * id), the time, how many records were scored, how many of them reached review, the weights version, the probe keys that were set aside
 * (key => 'empty' | 'unparsable', never the value) and the blocking passes that hit their candidate limit (the top candidates by the
 * pass's own similarity were kept).
 */
final readonly class LinkResult implements \JsonSerializable
{
    /**
     * @param list<Candidate>       $candidates
     * @param array<string, string> $ignored
     * @param list<string>          $capped
     *
     * @internal Built by the engine, not by application code.
     */
    public function __construct(
        public string $profile,
        public array $candidates,
        public float $tookMs,
        public int $candidatesScored,
        public int $matched,
        public int $weightsVersion,
        public array $ignored = [],
        public array $capped = [],
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'profile' => $this->profile,
            'candidates' => array_map(static fn(Candidate $c): array => $c->toArray(), $this->candidates),
            'took_ms' => $this->tookMs,
            'candidates_scored' => $this->candidatesScored,
            'matched' => $this->matched,
            'weights_version' => $this->weightsVersion,
            'ignored' => $this->ignored,
            'capped' => $this->capped,
        ];
    }

    /** @return array<string, mixed> */
    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
