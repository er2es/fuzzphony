<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Lookup;

use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Support\Closest;
use Fuzzphony\RecordLinkage\Compare\IdSchemes;
use Fuzzphony\RecordLinkage\Definition\Comparator;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Parse\DateParser;
use Fuzzphony\RecordLinkage\Text\Normalizer;

/**
 * @internal (experimental) The probe of one lookup, checked against the comparators the viewer may see. A key that is not one of
 * them (unknown, or hidden from the viewer) is refused like an unknown key; an empty or unusable value is set aside in $ignored.
 * Every message names the key, never the value.
 */
final readonly class Probe
{
    /** A value longer than this is refused: no name, date or identifier is that long, and nothing reads it in full. */
    public const int MAX_LENGTH = 255;

    /**
     * @param array<string, string|\DateTimeInterface> $values  field => usable value, in the profile's order
     * @param array<string, string>                    $ignored field => why it is not used ('empty', 'unparsable')
     * @param list<string>                             $keys    the keys given, in the profile's order (what the search log records)
     * @param array<string, string>                    $alternatives an alsoAgainst field => the probe's value of it (a birth name): looked up
     *                                                               and compared by its name comparator, never a comparator of its own
     */
    private function __construct(
        public array $values,
        public array $ignored,
        public array $keys,
        public array $alternatives = [],
    ) {}

    /**
     * @param list<string>         $visible the compared fields the viewer may see, in the profile's order
     * @param array<mixed, mixed>  $input   field => value: a string (an int is taken as its digits), a DateTimeInterface for a date, null = not given
     * @param list<string>         $also    the alsoAgainst fields the viewer may see (of visible comparators): accepted as probe keys too
     *
     * @throws InvalidQuery
     */
    public static function of(ProfileDefinition $profile, array $visible, LocalePack $pack, array $input, array $also = []): self
    {
        $also = array_values(array_filter($also, static fn(string $f): bool => !in_array($f, $visible, true) && array_any($profile->compare, static fn(Comparator $c, int|string $field): bool => $c->alsoAgainst === $f && in_array($field, $visible, true))));
        $visible = [...$visible, ...$also];
        $unknown = array_values(array_filter(array_keys($input), static fn(int|string $key): bool => !in_array($key, $visible, true)));
        if ($unknown !== []) {
            $key = (string) $unknown[0];
            $hint = Closest::of($key, $visible);

            throw new InvalidQuery(sprintf(
                'Linkage profile "%s" has no probe key "%s".%s Keys: %s.',
                $profile->name,
                $key,
                $hint !== null ? sprintf(' Did you mean "%s"?', $hint) : '',
                $visible === [] ? '(none)' : implode(', ', $visible),
            ));
        }
        $values = [];
        $alternatives = [];
        $ignored = [];
        $keys = [];
        foreach ($visible as $field) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            $keys[] = $field;
            $type = isset($profile->compare[$field]) ? $profile->compare[$field]->type : Comparator::PERSON_NAME; // an alsoAgainst field: a person name
            $value = self::value($profile, $field, $type, $input[$field]);
            $reason = $value === null ? 'empty' : self::unusable($profile, $field, $type, $pack, $value);
            if ($value === null || $reason !== null) {
                $ignored[$field] = $reason;
            } elseif (in_array($field, $also, true)) {
                $alternatives[$field] = self::text($value);
            } else {
                $values[$field] = $value;
            }
        }

        return new self($values, $ignored, $keys, $alternatives);
    }

    /** @throws InvalidQuery */
    private static function value(ProfileDefinition $profile, string $field, string $type, mixed $value): string|\DateTimeInterface|null
    {
        if ($value instanceof \DateTimeInterface && $type === Comparator::DATE) {
            return $value;
        }
        if (is_int($value)) {
            $value = (string) $value;
        }
        if ($value !== null && !is_string($value)) {
            throw new InvalidQuery(sprintf('Probe key "%s" of linkage profile "%s" takes a string%s.', $field, $profile->name, $type === Comparator::DATE ? ' or a DateTimeInterface' : ''));
        }
        if ($value !== null && (!mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0"))) {
            throw new InvalidQuery(sprintf('Probe key "%s" of linkage profile "%s" is not valid UTF-8 text (invalid bytes or a NUL byte).', $field, $profile->name));
        }
        if ($value !== null && mb_strlen($value) > self::MAX_LENGTH) {
            throw new InvalidQuery(sprintf('Probe key "%s" of linkage profile "%s" is longer than %d characters.', $field, $profile->name, self::MAX_LENGTH));
        }
        $value = $value === null ? '' : trim($value);

        return $value === '' ? null : $value;
    }

    /** The text of a value: only a date takes a DateTimeInterface (value()), whose ISO day this is. */
    public static function text(string|\DateTimeInterface $value): string
    {
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value;
    }

    private static function unusable(ProfileDefinition $profile, string $field, string $type, LocalePack $pack, string|\DateTimeInterface $value): ?string
    {
        if ($type === Comparator::DATE) {
            return (new DateParser($pack))->parse($value) === null ? 'unparsable' : null;
        }
        $value = self::text($value);
        $normal = $type === Comparator::IDENTIFIER
            ? (new IdSchemes($pack))->get($profile->compare[$field]->scheme ?? 'generic')->normalize($value)
            : Normalizer::normalize($value);

        return $normal === '' ? 'empty' : null;
    }
}
