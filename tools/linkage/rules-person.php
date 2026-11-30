<?php

declare(strict_types=1);

// The person rules of the hard-case bench (the YAML `rules:` shape); tuned on the generator data, see README 'Hard-case' section.
return [
    // hard evidence: the same valid tax id and the same birth date is the same person, whatever the name says (a second marriage)
    'id_and_date' => ['all' => ['tax_id' => 'exact_valid', 'birth_date' => 'exact'], 'floor' => 'match'],
    // two different valid tax ids: two people (a twin, a namesake), never a match
    'id_veto' => ['all' => ['tax_id' => 'both_valid'], 'bits' => -10, 'cap' => 'review'],
    // birth dates far apart (a parent and a child) without an agreeing id
    'date_veto' => ['all' => ['birth_date' => 'years_apart>15'], 'none' => ['tax_id' => 'agree'], 'cap' => 'non_match'],
    // the same family name and birth date but another given name (not its initial): a twin, whether the mother and place are known or not
    'twin_guard' => ['all' => ['birth_date' => ['exact', 'swapped'], 'name' => 'family_only'], 'none' => ['name' => 'given_initial', 'tax_id' => 'agree'], 'bits' => -12, 'cap' => 'review'],
    // the birth date agrees, the name does not (a married woman without her birth name, or her twin sister): a review case, not a match
    'name_conflict' => ['all' => ['birth_date' => 'agree', 'name' => ['disagree', 'similar']], 'none' => ['tax_id' => 'agree'], 'cap' => 'review'],
    // a name alone (nothing else agrees) is no identity
    'name_only' => ['all' => ['name' => 'agree'], 'none' => ['birth_date' => 'agree', 'mother_name' => 'agree', 'tax_id' => 'agree'], 'cap' => 'review'],
    // the same mother and family name, another given name and birth date: a sibling
    'sibling_guard' => ['all' => ['mother_name' => 'agree', 'name' => 'family_only', 'birth_date' => 'disagree'], 'none' => ['name' => 'given_initial', 'tax_id' => 'agree'], 'bits' => -6],
    // the same name and birth date but another mother: two people, whatever the place says (a namesake born in the same town)
    'mother_conflict' => ['all' => ['name' => 'agree', 'birth_date' => 'agree', 'mother_name' => 'disagree'], 'none' => ['tax_id' => 'agree'], 'cap' => 'review'],
    // the same name and birth date, nothing else agrees and the mother, the place or the id disagrees: a namesake
    'namesake' => ['all' => ['name' => 'agree', 'birth_date' => 'agree'], 'any' => ['mother_name' => 'disagree', 'birth_place' => 'disagree', 'tax_id' => 'disagree'], 'none' => ['mother_name' => 'agree', 'birth_place' => 'agree', 'tax_id' => 'agree'], 'bits' => -8, 'cap' => 'review'],
];
