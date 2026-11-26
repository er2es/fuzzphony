<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Parse;

use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Text\Normalizer;

/** @internal Place name: normalised, alias map applied ("Bp." -> budapest), a Roman-numeral district suffix ("XI. ker.") dropped. */
final class PlaceParser
{
    public function __construct(private readonly LocalePack $pack)
    {
    }

    /** The canonical place, '' when nothing is left. */
    public function parse(string $raw): string
    {
        $place = Normalizer::normalize($raw);
        if (isset($this->pack->places[$place])) {
            return $this->pack->places[$place];
        }
        $stripped = trim((string) preg_replace('/\s+(?:[ivxlc]+\s+)?ker(?:ulet)?$/', '', $place));
        if ($stripped !== '' && $stripped !== $place) {
            $place = $stripped;
        }

        return $this->pack->places[$place] ?? $place;
    }

    /** The region of a canonical place, when the pack knows it. */
    public function region(string $place): ?string
    {
        return $this->pack->regions[$place] ?? null;
    }
}
