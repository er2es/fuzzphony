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
    // same birth date and mother, the same family name but another given name: a twin
    'twin_guard' => ['all' => ['birth_date' => 'exact', 'mother_name' => 'agree', 'name' => 'family_only'], 'none' => ['name' => 'given_initial', 'tax_id' => 'agree'], 'bits' => -12, 'cap' => 'review'],
    // the same mother and family name, another given name and birth date: a sibling
    'sibling_guard' => ['all' => ['mother_name' => 'agree', 'name' => 'family_only', 'birth_date' => 'disagree'], 'none' => ['name' => 'given_initial', 'tax_id' => 'agree'], 'bits' => -6],
    // the same name and birth date, but the mother, the place or the id disagree (two of them): a namesake
    'namesake' => ['all' => ['name' => ['exact', 'same_tokens', 'nickname'], 'birth_date' => 'exact'], 'any' => ['mother_name' => 'disagree', 'birth_place' => 'disagree', 'tax_id' => 'disagree'], 'any_min' => 2, 'none' => ['mother_name' => 'agree', 'tax_id' => 'agree'], 'bits' => -8, 'cap' => 'review'],
];
