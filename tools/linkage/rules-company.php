<?php

declare(strict_types=1);

// The company rules of the hard-case bench (the YAML `rules:` shape); tuned on the generator data, see README 'Hard-case' section.
return [
    // the same valid tax number and registration number: the same company after a rename or a move
    'ids_agree' => ['all' => ['tax_number' => 'exact_valid', 'reg_number' => 'exact_valid'], 'floor' => 'match'],
    // a different tax or registration number and no agreeing one: another company of the same name (a review case at most)
    'id_conflict' => ['any' => ['tax_number' => 'disagree', 'reg_number' => 'disagree'], 'none' => ['tax_number' => 'agree', 'reg_number' => 'agree'], 'cap' => 'review'],
    // ... and when both are valid identifiers, it is strong evidence against
    'id_veto' => ['any' => ['tax_number' => 'both_valid', 'reg_number' => 'both_valid'], 'none' => ['tax_number' => 'agree', 'reg_number' => 'agree'], 'bits' => -6],
];
