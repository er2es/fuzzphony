<?php

declare(strict_types=1);

namespace App\Linkage;

use App\Service\Linkage as Service;

/**
 * The probe form of the Linkage page, stateless: the controls of a profile (labelled and hinted in the language of the examples), the
 * filled fields as a probe, and the language rules. The component keeps the values (its LiveProps) and passes them in.
 */
final class ProbeForm
{
    /** field => the component's property that holds it */
    public const array PROPERTY = [
        'name' => 'name', 'birth_date' => 'birthDate', 'birth_place' => 'birthPlace', 'mother_name' => 'motherName',
        'tax_id' => 'taxId', 'tax_number' => 'taxNumber', 'reg_number' => 'regNumber', 'city' => 'city',
    ];

    /**
     * @param array<string, string> $values field => the text in the form
     *
     * @return array<string, array{label: string, hint: string, value: string}>
     */
    public function controls(string $profile, string $lang, array $values): array
    {
        $en = $lang === 'en' ? (Service::PROFILES[$profile]['en'] ?? []) : [];
        $out = [];
        foreach (Service::PROFILES[$profile]['fields'] as $field => $label) {
            if ($en !== [] && !isset($en['hints'][$field])) {
                continue; // the English rows have no such value
            }
            $out[$field] = ['label' => $en['labels'][$field] ?? $label, 'hint' => $en['hints'][$field] ?? Service::PROFILES[$profile]['hints'][$field], 'value' => $values[$field] ?? ''];
        }

        return $out;
    }

    /**
     * @param array<string, array{label: string, hint: string, value: string}> $controls
     *
     * @return array<string, string> the filled fields (field => text), trimmed and cut to 100 characters; a field that is not shown is never searched
     */
    public function probe(array $controls): array
    {
        $probe = [];
        foreach ($controls as $field => $control) {
            $value = mb_substr(trim($control['value']), 0, 100);
            if ($value !== '') {
                $probe[$field] = $value;
            }
        }

        return $probe;
    }

    /** A short note under the form when the English examples lack a field. */
    public function note(string $profile, string $lang): ?string
    {
        return $lang === 'en' ? (Service::PROFILES[$profile]['en']['note'] ?? null) : null;
    }

    /** The language of the examples: the prefix of the chip when there is one, else the chosen language. */
    public function lang(string $chip, string $lang): string
    {
        $prefix = substr($chip, 0, 2);

        return ($prefix === 'en' || $prefix === 'hu' ? $prefix : $lang) === 'en' ? 'en' : 'hu';
    }
}
