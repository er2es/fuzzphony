<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\EasyAdmin;

/** @internal The rows a part of the search condition selects, as the index answers it: any of the word lists, or an id typed as it is. */
final readonly class Lookup
{
    /**
     * @param list<list<array{parameter: string, fields: list<string>}>> $any every word of one of these lists must be in one of its fields
     * @param list<string>                                               $ids parameters that hold an id
     */
    public function __construct(public array $any, public array $ids = []) {}

    /** Both conditions as one lookup; null when that is not a plain list of words any more. */
    public function and(self $other): ?self
    {
        return $this->ids === [] && $other->ids === [] && count($this->any) === 1 && count($other->any) === 1
            ? new self([[...$this->any[0], ...$other->any[0]]])
            : null;
    }

    public function or(self $other): self
    {
        $any = $this->any;
        foreach ($other->any as $words) {
            // the same word in another field is one word with one more field
            $same = count($words) === 1 ? array_find_key($any, static fn(array $all): bool => count($all) === 1 && $all[0]['parameter'] === $words[0]['parameter']) : null;
            if ($same === null) {
                $any[] = $words;
            } else {
                $any[$same] = [['parameter' => $words[0]['parameter'], 'fields' => [...$any[$same][0]['fields'], ...$words[0]['fields']]]];
            }
        }

        return new self(array_values($any), [...$this->ids, ...$other->ids]);
    }
}
