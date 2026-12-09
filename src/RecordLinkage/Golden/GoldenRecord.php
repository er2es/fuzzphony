<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Golden;

/**
 * @experimental Public, but without a BC promise until declared stable. The golden record of a cluster, computed at read time: the surviving value of every index field the viewer may
 * see, with its provenance, and how many fields were left out because the viewer may not see them (counted, never named).
 */
final readonly class GoldenRecord implements \JsonSerializable
{
    /**
     * @param array<string, GoldenField> $fields
     *
     * @internal Built by the engine, not by application code.
     */
    public function __construct(
        public int $clusterId,
        public int $size,
        public array $fields,
        public int $hiddenFields = 0,
    ) {}

    /** @return array{cluster_id: int, size: int, fields: array<string, array<string, mixed>>, hidden_fields: int} */
    public function toArray(): array
    {
        return ['cluster_id' => $this->clusterId, 'size' => $this->size, 'fields' => array_map(static fn(GoldenField $f): array => $f->toArray(), $this->fields), 'hidden_fields' => $this->hiddenFields];
    }

    /** @return array{cluster_id: int, size: int, fields: array<string, array<string, mixed>>, hidden_fields: int} */
    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
