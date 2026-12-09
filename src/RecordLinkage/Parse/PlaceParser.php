<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Parse;

use Fuzzphony\RecordLinkage\Locale\Gazetteer;
use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Text\Normalizer;

/** @internal Place name: normalised, alias map applied ("Bp." -> budapest), a Roman-numeral district suffix ("XI. ker.") dropped. */
final class PlaceParser
{
    public function __construct(private readonly LocalePack $pack) {}

    /** The canonical place, '' when nothing is left. */
    public function parse(string $raw, bool $withGazetteer = true): string
    {
        $place = Normalizer::normalize($raw);
        $gazetteer = $withGazetteer ? $this->pack->gazetteer : null;
        if ($gazetteer !== null) {
            $id = $this->lookup($gazetteer, $place);
            if ($id !== null) {
                return $gazetteer->label($id);
            }
        }
        if (isset($this->pack->places[$place])) {
            return $this->pack->places[$place];
        }
        $stripped = trim((string) preg_replace('/\s+(?:[ivxlc]+\s+)?ker(?:ulet)?$/', '', $place));
        if ($stripped !== '' && $stripped !== $place) {
            $place = $stripped;
        }

        return $this->pack->places[$place] ?? $place;
    }

    public function fingerprint(): ?string
    {
        return $this->pack->gazetteer?->fingerprint();
    }

    public function hasGazetteer(): bool
    {
        return $this->pack->gazetteer !== null;
    }

    /** The gazetteer id of a place (spelling, alias, historical name, district), null without a gazetteer or for an unknown name. */
    public function id(string $raw): ?string
    {
        $gazetteer = $this->pack->gazetteer;

        return $gazetteer === null ? null : $this->lookup($gazetteer, Normalizer::normalize($raw));
    }

    /** @return list<string> the containing places of an id, nearest first */
    public function ancestors(string $id): array
    {
        return $this->pack->gazetteer?->ancestors($id) ?? [];
    }

    private function lookup(Gazetteer $gazetteer, string $place): ?string
    {
        $id = $gazetteer->canonical($place) ?? $gazetteer->canonical((string) preg_replace('/(?<=\s)kerulet$/', 'ker', $place));
        if ($id !== null) {
            return $id;
        }
        $stripped = trim((string) preg_replace('/\s+(?:[ivxlc]+\s+)?ker(?:ulet)?$/', '', $place));

        return $stripped !== '' && $stripped !== $place ? $gazetteer->canonical($stripped) : null;
    }

    /** The region of a canonical place, when the pack knows it. */
    public function region(string $place): ?string
    {
        return $this->pack->regions[$place] ?? null;
    }
}
