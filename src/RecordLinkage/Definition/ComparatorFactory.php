<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Definition;

use Fuzzphony\RecordLinkage\Compare\CompanyNameComparator;
use Fuzzphony\RecordLinkage\Compare\Comparator as Working;
use Fuzzphony\RecordLinkage\Compare\DateComparator;
use Fuzzphony\RecordLinkage\Compare\ExactComparator;
use Fuzzphony\RecordLinkage\Compare\IdentifierComparator;
use Fuzzphony\RecordLinkage\Compare\IdSchemes;
use Fuzzphony\RecordLinkage\Compare\PersonNameComparator;
use Fuzzphony\RecordLinkage\Compare\PlaceComparator;
use Fuzzphony\RecordLinkage\Compare\StringComparator;
use Fuzzphony\RecordLinkage\Locale\LocalePack;

/** @internal (experimental) Turns the description of a profile's comparators into working comparators for a locale pack. */
final class ComparatorFactory
{
    /** @return array<string, Working> field => comparator */
    public static function build(ProfileDefinition $profile, LocalePack $pack): array
    {
        $schemes = new IdSchemes($pack);
        $built = [];
        foreach ($profile->compare as $field => $spec) {
            $comparator = match ($spec->type) {
                Comparator::PERSON_NAME => new PersonNameComparator($pack),
                Comparator::COMPANY_NAME => new CompanyNameComparator($pack),
                Comparator::DATE => new DateComparator($pack),
                Comparator::PLACE => new PlaceComparator($pack),
                Comparator::STRING => new StringComparator(),
                Comparator::EXACT => new ExactComparator(),
                default => new IdentifierComparator($schemes->get($spec->scheme ?? 'generic')),
            };
            if ($spec->cjkFold) {
                $comparator->foldCjk($spec->cjkZh);
            }
            $built[$field] = $comparator;
        }

        return $built;
    }
}
