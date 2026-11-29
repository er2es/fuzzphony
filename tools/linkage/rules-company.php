<?php

declare(strict_types=1);

// The company rules of the hard-case bench (the YAML `rules:` shape).
return [
    // a different valid tax or registration number and no agreeing one: another company of the same name
    'id_veto' => ['any' => ['tax_number' => 'both_valid', 'reg_number' => 'both_valid'], 'none' => ['tax_number' => 'agree', 'reg_number' => 'agree'], 'bits' => -10, 'cap' => 'review'],
    // the same valid tax number and registration number: the same company after a rename or a move
    'ids_agree' => ['all' => ['tax_number' => 'exact_valid', 'reg_number' => 'exact_valid'], 'floor' => 'match'],
];
