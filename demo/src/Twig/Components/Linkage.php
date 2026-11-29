<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Service\Linkage as Service;
use Fuzzphony\Core\Exception\FuzzphonyException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\LiveComponent\Metadata\UrlMapping;

/**
 * The record-linkage lookup: a probe form per profile, example chips from the seeded data, the candidates with the per-field explanation.
 * Every field is in the address (only a value that differs from the default is written, see App\EventListener\LiveUrlDefaults). All panels
 * are rendered on every update and the radios switch between them in the browser, as on the Tune page.
 */
#[AsLiveComponent]
final class Linkage
{
    use DefaultActionTrait;

    #[LiveProp(writable: true, url: new UrlMapping(as: 'p'))] public string $profile = 'person';
    /** The example chip the form was filled from (key like `hu-typo`): while the values still equal it, the ground truth of its entity is known. */
    #[LiveProp(writable: true, url: new UrlMapping(as: 'c'))] public string $chip = '';
    /** The language of the example chips shown (hu | en); the lookup itself is bilingual. A chip of the other language selects it. */
    #[LiveProp(writable: true, url: true)] public string $lang = 'hu';
    #[LiveProp(writable: true, url: true)] public string $name = '';
    #[LiveProp(writable: true, url: new UrlMapping(as: 'birth_date'))] public string $birthDate = '';
    #[LiveProp(writable: true, url: new UrlMapping(as: 'birth_place'))] public string $birthPlace = '';
    #[LiveProp(writable: true, url: new UrlMapping(as: 'mother_name'))] public string $motherName = '';
    #[LiveProp(writable: true, url: new UrlMapping(as: 'tax_id'))] public string $taxId = '';
    #[LiveProp(writable: true, url: new UrlMapping(as: 'tax_number'))] public string $taxNumber = '';
    #[LiveProp(writable: true, url: new UrlMapping(as: 'reg_number'))] public string $regNumber = '';
    #[LiveProp(writable: true, url: true)] public string $city = '';
    #[LiveProp(writable: true, url: true)] public bool $analyze = false;
    /** results | sql | weights | clusters (the radios switch it in the browser, see history_controller.js) */
    #[LiveProp(writable: true, url: true)] public string $view = 'results';

    /** @var array<string, mixed>|null */
    private ?array $outcome = null;
    private ?string $error = null;

    public function __construct(
        private readonly Service $linkage,
        #[Autowire('%env(bool:DEMO_ALLOW_ANALYZE)%')] private readonly bool $analyzeAllowed = false,
    ) {}

    public function getActiveProfile(): string
    {
        return isset(Service::PROFILES[$this->profile]) ? $this->profile : 'person';
    }

    /** @return array<string, array{label: string, hint: string, value: string}> field => the form control of the profile, labelled and hinted in the language of the examples */
    public function getControls(): array
    {
        $profile = $this->getActiveProfile();
        $en = $this->getActiveLang() === 'en' ? (Service::PROFILES[$profile]['en'] ?? []) : [];
        $out = [];
        foreach (Service::PROFILES[$profile]['fields'] as $field => $label) {
            if ($en !== [] && !isset($en['hints'][$field])) {
                continue; // the English rows have no such value
            }
            $out[$field] = ['label' => $en['labels'][$field] ?? $label, 'hint' => $en['hints'][$field] ?? Service::PROFILES[$profile]['hints'][$field], 'value' => $this->value($field)];
        }

        return $out;
    }

    /** @return array{key: string, from: int, label: string} */
    public function band(float $similarity): array
    {
        return Service::band($similarity);
    }

    /** @return list<array{key: string, from: int, label: string}> */
    public function getBands(): array
    {
        return Service::BANDS;
    }

    /** A short note under the form when the English examples lack a field. */
    public function getNote(): ?string
    {
        return $this->getActiveLang() === 'en' ? (Service::PROFILES[$this->getActiveProfile()]['en']['note'] ?? null) : null;
    }

    /** @return array<string, string> the filled fields (field => text), trimmed and cut to 100 characters */
    public function getProbe(): array
    {
        $probe = [];
        foreach (Service::fields($this->getActiveProfile()) as $field) {
            $value = mb_substr(trim($this->value($field)), 0, 100);
            if ($value !== '') {
                $probe[$field] = $value;
            }
        }

        return $probe;
    }

    private function value(string $field): string
    {
        return match ($field) {
            'name' => $this->name, 'birth_date' => $this->birthDate, 'birth_place' => $this->birthPlace,
            'mother_name' => $this->motherName, 'tax_id' => $this->taxId, 'tax_number' => $this->taxNumber, 'reg_number' => $this->regNumber,
            default => $this->city,
        };
    }

    private function set(string $field, string $value): void
    {
        if (!in_array($field, Service::fields($this->getActiveProfile()), true)) {
            return; // a chip of an older cache or an old address may carry a field the profile no longer has (birth_name)
        }
        match ($field) {
            'name' => $this->name = $value, 'birth_date' => $this->birthDate = $value,
            'birth_place' => $this->birthPlace = $value, 'mother_name' => $this->motherName = $value, 'tax_id' => $this->taxId = $value,
            'tax_number' => $this->taxNumber = $value, 'reg_number' => $this->regNumber = $value, default => $this->city = $value,
        };
    }

    /** @return array<string, array{label: string, locale: string, probe: array<string, string>, source: int|null, entity: int|null, size: int}> */
    public function getChips(): array
    {
        return $this->linkage->chips($this->getActiveProfile());
    }

    public function getActiveLang(): string
    {
        $prefix = substr($this->chip, 0, 2);
        $lang = $prefix === 'en' || $prefix === 'hu' ? $prefix : $this->lang;

        return $lang === 'en' ? 'en' : 'hu';
    }

    /** An example chip fills the form; only the keys of the chips of the profile are taken. */
    #[LiveAction]
    public function tryChip(#[LiveArg] string $key): void
    {
        $chip = $this->getChips()[$key] ?? null;
        if ($chip === null) {
            return;
        }
        $this->clearFields();
        foreach ($chip['probe'] as $field => $value) {
            $this->set($field, $value);
        }
        $this->chip = $key;
    }

    #[LiveAction]
    public function clearField(#[LiveArg] string $name): void
    {
        if (in_array($name, Service::fields($this->getActiveProfile()), true)) {
            $this->set($name, '');
        }
    }

    #[LiveAction]
    public function clearAll(): void
    {
        $this->clearFields();
        $this->chip = '';
    }

    private function clearFields(): void
    {
        foreach (Service::fields($this->getActiveProfile()) as $field) {
            $this->set($field, '');
        }
    }

    /** The chip's ground truth while the form still holds exactly its values (a changed probe is a different one: no truth). */
    public function getActiveChip(): ?array
    {
        $chip = $this->getChips()[$this->chip] ?? null;

        return $chip !== null && $chip['probe'] === $this->getProbe() ? $chip : null;
    }

    public function getFilterCount(): int
    {
        return count($this->getProbe());
    }

    public function getRows(): int
    {
        return $this->linkage->rows($this->getActiveProfile());
    }

    /** @return array<string, mixed>|null */
    public function getWeights(): ?array
    {
        return $this->linkage->weights($this->getActiveProfile());
    }

    /** @return array<string, string> */
    public function getComparators(): array
    {
        return $this->linkage->comparators($this->getActiveProfile());
    }

    public function isAnalyzeAllowed(): bool
    {
        return $this->analyzeAllowed;
    }

    public function getError(): ?string
    {
        $this->getOutcome();

        return $this->error;
    }

    /** @return array<string, mixed>|null */
    public function getOutcome(): ?array
    {
        if ($this->outcome !== null || $this->error !== null) {
            return $this->outcome;
        }
        $probe = $this->getProbe();
        if ($probe === [] || $this->getRows() === 0) {
            return null;
        }
        try {
            $outcome = $this->linkage->lookup($this->getActiveProfile(), $probe, $this->getActiveChip());
            $outcome['plan'] = $outcome['statement'] === null ? [] : $this->linkage->plan($outcome['statement'], $this->analyze && $this->analyzeAllowed);
        } catch (FuzzphonyException $e) {
            $this->error = $e->getMessage();

            return null;
        }

        return $this->outcome = $outcome;
    }
}
