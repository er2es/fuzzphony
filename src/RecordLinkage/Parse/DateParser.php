<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Parse;

use Fuzzphony\RecordLinkage\Locale\LocalePack;

/**
 * @internal Dates: ISO `yyyy-mm-dd`, `yyyy.mm.dd.`, `yyyy/mm/dd`, `dd/mm/yyyy` (also `dd.mm.yyyy`, `dd-mm-yyyy`), `mm/dd/yyyy` only
 * when the pack's date order is `mdy` (the en_US hint), partial `yyyy` and `yyyy-mm`. Anything else, or an impossible date, is null.
 */
final class DateParser
{
    public function __construct(private readonly LocalePack $pack)
    {
    }

    public function parse(string|\DateTimeInterface $value): ?PartialDate
    {
        if ($value instanceof \DateTimeInterface) {
            return new PartialDate((int) $value->format('Y'), (int) $value->format('n'), (int) $value->format('j'));
        }
        $text = trim($value);
        $text = rtrim($text, ". \t");
        if (preg_match('/^(\d{4})(?:[-.\/ ]+(\d{1,2})(?:[-.\/ ]+(\d{1,2}))?)?$/', $text, $m) === 1) {
            return $this->build((int) $m[1], isset($m[2]) ? (int) $m[2] : null, isset($m[3]) ? (int) $m[3] : null);
        }
        if (preg_match('/^(\d{1,2})[-.\/ ]+(\d{1,2})[-.\/ ]+(\d{4})$/', $text, $m) === 1) {
            return $this->pack->dateOrder === 'mdy'
                ? $this->build((int) $m[3], (int) $m[1], (int) $m[2])
                : $this->build((int) $m[3], (int) $m[2], (int) $m[1]);
        }

        return null;
    }

    private function build(int $year, ?int $month, ?int $day): ?PartialDate
    {
        if ($year < 1000 || $year > 2999) {
            return null;
        }
        if ($month === null) {
            return new PartialDate($year);
        }
        if ($month < 1 || $month > 12) {
            return null;
        }
        if ($day === null) {
            return new PartialDate($year, $month);
        }

        return checkdate($month, $day, $year) ? new PartialDate($year, $month, $day) : null;
    }
}
