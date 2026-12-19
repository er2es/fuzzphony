<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Linkage\ClusterView;
use App\Service\GoldenDesk;
use App\Linkage\PrivacyView;
use App\Linkage\ProbeForm;
use App\Service\Linkage as Service;
use App\Service\DemoRecords;
use App\Service\LinkageRuns;
use App\Service\PrivacyDesk;
use App\Service\ReviewDesk;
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
    /** results | sql | weights | clusters | review | quality | privacy (the radios switch it in the browser, see history_controller.js) */
    #[LiveProp(writable: true, url: true)] public string $view = 'results';
    /** The Privacy tab: the key looked at (a row id), what it shows ('' the subject report | dry | done) and the last real erasure of this request. */
    #[LiveProp(writable: true, url: new UrlMapping(as: 'pk'))] public string $privacyKey = '';
    #[LiveProp(writable: true, url: new UrlMapping(as: 'pa'))] public string $privacyShow = '';
    /** @var array<string, mixed>|null */
    #[LiveProp] public ?array $erasure = null;
    /** The Clusters tab: the chip (largest | guard | wrong | split), the page and the cluster whose members are open. */
    #[LiveProp(writable: true, url: new UrlMapping(as: 'cf'))] public string $clusterFilter = 'largest';
    #[LiveProp(writable: true, url: new UrlMapping(as: 'cp'))] public int $clusterPage = 1;
    #[LiveProp(writable: true, url: new UrlMapping(as: 'cl'))] public int $cluster = 0;

    /**
     * The Review tab's bulk decisions (only with DEMO_ALLOW_DECIDE=1): the form (its filters are in the address, so a view can be shared or saved; the note is not), the signature of the form a dry run has seen (the apply button
     * unlocks only for it), the last result and the last applied run of this page (what the undo button reverts).
     *
     * @var array<string, string> field => any|equal|different|both-present
     */
    #[LiveProp(writable: true, url: new UrlMapping(as: 'br'))] public array $bulkRel = [];
    #[LiveProp(writable: true, url: new UrlMapping(as: 'ba'))] public string $bulkAnswer = 'same';
    #[LiveProp(writable: true, url: new UrlMapping(as: 'bmin'))] public string $bulkMin = '';
    #[LiveProp(writable: true, url: new UrlMapping(as: 'bmax'))] public string $bulkMax = '';
    #[LiveProp(writable: true, url: new UrlMapping(as: 'bn'))] public int $bulkPairs = ReviewDesk::BULK_DEFAULT;
    #[LiveProp(writable: true)] public string $bulkNote = '';
    #[LiveProp] public string $bulkChecked = '';
    /** @var array<string, mixed>|null */
    #[LiveProp] public ?array $bulkResult = null;
    /** @var array<string, mixed>|null the form of the last applied (not undone) bulk decision of this page */
    #[LiveProp] public ?array $bulkLast = null;
    #[LiveProp] public string $bulkError = '';
    /** @var array<string, mixed>|null the last dry-run refit report of the Active learning panel */
    #[LiveProp] public ?array $refitResult = null;

    /** @var array<string, mixed>|null */
    private ?array $outcome = null;
    private ?string $error = null;
    /** @var array<string, array<string, array{label: string, locale: string, probe: array<string, string>, source: int|null, entity: int|null, size: int}>> the chips of a profile, read once per render */
    private array $chipMemo = [];
    /** @var array<string, int> */
    private array $rowMemo = [];

    public function __construct(
        private readonly Service $linkage,
        private readonly DemoRecords $records,
        private readonly LinkageRuns $runs,
        private readonly ReviewDesk $reviewDesk,
        private readonly PrivacyDesk $privacyDesk,
        private readonly ProbeForm $form,
        private readonly ClusterView $clusters,
        private readonly GoldenDesk $goldenDesk,
        private readonly PrivacyView $privacy,
        #[Autowire('%env(demoflag:DEMO_ALLOW_ANALYZE)%')] private readonly bool $analyzeAllowed = false,
    ) {}

    public function getActiveProfile(): string
    {
        return isset(Service::PROFILES[$this->profile]) ? $this->profile : 'person';
    }

    /** @return array<string, array{label: string, hint: string, value: string}> field => the form control of the profile, labelled and hinted in the language of the examples */
    public function getControls(): array
    {
        return $this->form->controls($this->getActiveProfile(), $this->getActiveLang(), array_map(fn(string $prop): string => $this->$prop, ProbeForm::PROPERTY));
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
        return $this->form->note($this->getActiveProfile(), $this->getActiveLang());
    }

    /** @return array<string, string> the filled fields (field => text), trimmed and cut to 100 characters */
    public function getProbe(): array
    {
        return $this->form->probe($this->getControls());
    }

    private function set(string $field, string $value): void
    {
        if (!in_array($field, Service::fields($this->getActiveProfile()), true)) {
            return; // a chip of an older cache or an old address may carry a field the profile no longer has (birth_name)
        }
        $this->{ProbeForm::PROPERTY[$field]} = $value;
    }

    /** @return array<string, array{label: string, locale: string, probe: array<string, string>, source: int|null, entity: int|null, size: int}> */
    public function getChips(): array
    {
        return $this->chipMemo[$this->getActiveProfile()] ??= $this->linkage->chips($this->getActiveProfile());
    }

    public function getActiveLang(): string
    {
        return $this->form->lang($this->chip, $this->lang);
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
        return $this->rowMemo[$this->getActiveProfile()] ??= $this->records->estimatedRows($this->getActiveProfile());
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

    public function isExportAllowed(): bool
    {
        return $this->goldenDesk->exportAllowed();
    }

    public function isDecideAllowed(): bool
    {
        return $this->reviewDesk->decideAllowed();
    }

    /** The last batch dedupe run of the profile with its numbers against the truth, or null (DEMO_LINKAGE_DEDUPE=0 or not yet run). */
    public function getRun(): ?array
    {
        $run = $this->runs->lastRun($this->getActiveProfile());
        $analysis = $run === null ? null : $this->runs->analysis($this->getActiveProfile(), $run['id']);

        return $run === null || $analysis === null ? null : ['run' => $run, 'a' => $analysis];
    }

    /** @return array{filters: array<string, int>, rows: list<array<string, mixed>>, pages: int, page: int} */
    public function getClusterList(): array
    {
        return $this->clusters->list($this->getRun(), $this->getActiveProfile(), $this->clusterFilter, $this->clusterPage, $this->cluster);
    }

    #[LiveAction]
    public function setClusterFilter(#[LiveArg] string $key): void
    {
        $this->clusterFilter = $key;
        $this->clusterPage = 1;
        $this->cluster = 0;
    }

    #[LiveAction]
    public function clusterPageTo(#[LiveArg] int $page): void
    {
        $this->clusterPage = max(1, $page);
        $this->cluster = 0;
    }

    /** The golden record of the open cluster (null: none open, golden off for the profile, or no such cluster). */
    public function getGolden(): ?\Fuzzphony\RecordLinkage\Golden\GoldenRecord
    {
        return $this->view === 'clusters' && $this->cluster > 0 ? $this->goldenDesk->of($this->getActiveProfile(), $this->cluster) : null;
    }

    public function isGoldenOn(): bool
    {
        return $this->goldenDesk->enabled($this->getActiveProfile());
    }

    /** Hands a field of the golden record back to the survivorship rules (only with DEMO_ALLOW_DECIDE=1). */
    #[LiveAction]
    public function clearOverride(#[LiveArg] int $source, #[LiveArg] string $field): void
    {
        try {
            $this->goldenDesk->clear($this->getActiveProfile(), $source, $field);
        } catch (FuzzphonyException $e) {
            $this->error = $e->getMessage();
        }
    }

    /** Opens (or closes) the members of a cluster. */
    #[LiveAction]
    public function toggleCluster(#[LiveArg] int $id): void
    {
        $this->cluster = $this->cluster === $id ? 0 : $id;
    }

    /** @return array{total: int, pairs: list<array<string, mixed>>} */
    public function getReview(): array
    {
        return $this->view === 'review' ? $this->reviewDesk->review($this->getActiveProfile()) : ['total' => 0, 'pairs' => []];
    }

    /** Records the human decision of a review pair (only with DEMO_ALLOW_DECIDE=1); the pair leaves the queue. */
    #[LiveAction]
    public function decide(#[LiveArg] int $a, #[LiveArg] int $b, #[LiveArg] string $answer): void
    {
        try {
            $this->reviewDesk->decide($this->getActiveProfile(), $a, $b, $answer === 'same');
        } catch (FuzzphonyException $e) {
            $this->error = $e->getMessage();
        }
    }

    /** @return array{next: list<array<string, mixed>>, labels: array{same: int, different: int}, advice: \Fuzzphony\RecordLinkage\Active\Advice|null, error: string} */
    public function getActive(): array
    {
        return $this->reviewDesk->activeLearning($this->getActiveProfile());
    }

    /** The refit as a dry run (nothing is stored, nothing is activated): the held-out check of a candidate fitted from the decisions. */
    #[LiveAction]
    public function refitDry(): void
    {
        try {
            $this->refitResult = $this->reviewDesk->refitDry($this->getActiveProfile());
        } catch (FuzzphonyException $e) {
            $this->error = $e->getMessage();
        }
    }

    /** @return array{answer: string, min: string, max: string, rel: array<string, string>, note: string, pairs: int} */
    public function getBulkForm(): array
    {
        return ['answer' => $this->bulkAnswer, 'min' => $this->bulkMin, 'max' => $this->bulkMax, 'rel' => $this->bulkRel, 'note' => $this->bulkNote, 'pairs' => $this->bulkPairs];
    }

    /** @return array{fields: list<string>, relations: list<string>} */
    public function getBulkChoices(): array
    {
        return $this->reviewDesk->bulkChoices($this->getActiveProfile());
    }

    /** True while the form is what the last successful dry run saw: only then can it be applied. */
    public function isBulkReady(): bool
    {
        return $this->bulkChecked !== '' && $this->bulkResult !== null && !$this->bulkResult['applied'] && $this->bulkResult['selected'] <= $this->bulkPairs && $this->bulkChecked === $this->reviewDesk->bulkSignature($this->getActiveProfile(), $this->getBulkForm(), $this->bulkResult['undo']);
    }

    /** @return array<string, string> */
    public function getBulkLastText(): array
    {
        $f = $this->bulkLast;

        return $f === null ? [] : ['answer' => $f['answer'], 'range' => ($f['min'] === '' ? '' : 'from ' . $f['min']) . ($f['min'] !== '' && $f['max'] !== '' ? ' ' : '') . ($f['max'] === '' ? '' : 'up to ' . $f['max'])];
    }

    /** The dry run: counts and shows the pairs, changes nothing, and unlocks the apply button for exactly this form. */
    #[LiveAction]
    public function bulkDry(): void
    {
        $this->bulkRun(false, false, $this->getBulkForm());
    }

    /** Applies the bulk decision, only for a form a dry run has just seen. */
    #[LiveAction]
    public function bulkApply(): void
    {
        if (!$this->isBulkReady() || $this->bulkResult === null || $this->bulkResult['undo']) {
            $this->bulkError = 'Run the dry run first: the apply button works only for the criteria it has just counted.';

            return;
        }
        $form = $this->getBulkForm();
        if ($this->bulkRun(true, false, $form)) {
            $this->bulkLast = $form;
        }
    }

    /** The dry run of the undo of the last applied bulk decision (the same criteria, `--undo`). */
    #[LiveAction]
    public function bulkUndoDry(): void
    {
        if ($this->bulkLast !== null) {
            $this->bulkRun(false, true, $this->bulkLast);
        }
    }

    #[LiveAction]
    public function bulkUndoApply(): void
    {
        if ($this->bulkLast === null || $this->bulkResult === null || !$this->bulkResult['undo'] || $this->bulkResult['applied']
            || $this->bulkChecked !== $this->reviewDesk->bulkSignature($this->getActiveProfile(), $this->bulkLast, true)) {
            $this->bulkError = 'Run the undo dry run first.';

            return;
        }
        if ($this->bulkRun(true, true, $this->bulkLast)) {
            $this->bulkLast = null;
        }
    }

    /** @param array{answer: string, min: string, max: string, rel: array<string, string>, note: string, pairs: int} $form */
    private function bulkRun(bool $apply, bool $undo, array $form): bool
    {
        $this->bulkError = '';
        try {
            $this->bulkResult = $this->reviewDesk->bulk($this->getActiveProfile(), $form, $apply, $undo);
        } catch (FuzzphonyException $e) {
            $this->bulkResult = null;
            $this->bulkChecked = '';
            $this->bulkError = $e->getMessage();

            return false;
        }
        $this->bulkChecked = $apply ? '' : $this->reviewDesk->bulkSignature($this->getActiveProfile(), $form, $undo);

        return true;
    }

    public function getQuality(): ?array
    {
        $run = $this->runs->lastRun($this->getActiveProfile());
        if ($this->view !== 'quality' || $run === null) {
            return null;
        }
        try {
            return $this->reviewDesk->quality($this->getActiveProfile(), $run['id']);
        } catch (FuzzphonyException $e) {
            $this->error = $e->getMessage();

            return null;
        } catch (\Doctrine\DBAL\Exception) {
            $this->error = 'The quality sweep could not be computed in time (a database error); try again.';

            return null;
        }
    }

    public function isForgetAllowed(): bool
    {
        return $this->privacyDesk->forgetAllowed();
    }

    public function getPrivacyKeyInt(): ?int
    {
        $key = $this->privacy->key($this->privacyKey);
        if ($key === null && $this->view === 'privacy' && trim($this->privacyKey) === '') {
            // First open: show the subject report of a clustered row (read-only) so the tab is not an empty system.
            $chips = $this->privacy->chips($this->getActiveProfile());
            $key = $chips === [] ? null : (int) reset($chips);
        }

        return $key;
    }

    /** @return array<string, int> */
    public function getPrivacyChips(): array
    {
        return $this->view === 'privacy' ? $this->privacy->chips($this->getActiveProfile()) : [];
    }

    /** @return array<string, mixed>|null */
    public function getSubject(): ?array
    {
        $key = $this->getPrivacyKeyInt();

        return $this->view !== 'privacy' || $key === null ? null : $this->privacy->subject($this->getActiveProfile(), $key);
    }

    /** @return array<string, mixed>|null the dry run of the shown key */
    public function getDryRun(): ?array
    {
        $key = $this->getPrivacyKeyInt();

        return $this->view !== 'privacy' || $key === null || $this->privacyShow !== 'dry' ? null : $this->privacy->dryRun($this->getActiveProfile(), $key);
    }

    /** @return array{rows: list<array<string, mixed>>, verdict: string, ok: bool} */
    public function getAudit(): array
    {
        return $this->view === 'privacy' ? $this->privacy->audit($this->getActiveProfile()) : ['rows' => [], 'verdict' => '', 'ok' => true];
    }

    /** @return array<string, mixed>|null */
    public function getPrivacyStatus(): ?array
    {
        return $this->view === 'privacy' ? $this->privacy->status($this->getActiveProfile()) : null;
    }

    #[LiveAction]
    public function privacyKeyTo(#[LiveArg] string $key): void
    {
        $this->privacyKey = $key;
        $this->privacyShow = '';
        $this->erasure = null;
    }

    #[LiveAction]
    public function previewErasure(): void
    {
        $this->privacyShow = 'dry';
        $this->erasure = null;
    }

    /** The real erasure of the shown key: only with DEMO_ALLOW_FORGET=1; the page then shows the subject report again, empty. */
    #[LiveAction]
    public function erase(): void
    {
        $key = $this->getPrivacyKeyInt();
        if ($key === null || !$this->privacyDesk->forgetAllowed()) {
            return;
        }
        $this->erasure = $this->privacy->erase($this->getActiveProfile(), $key);
        if ($this->erasure !== null) {
            $this->privacyShow = 'done';
        }
    }

    public function isAnalyzeAllowed(): bool
    {
        return $this->analyzeAllowed;
    }

    public function getError(): ?string
    {
        $this->getOutcome();

        return $this->error ?? $this->privacy->error();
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
            $outcome = $this->linkage->lookup($this->getActiveProfile(), $probe, $this->getActiveChip(), $this->analyze && $this->analyzeAllowed);
        } catch (FuzzphonyException $e) {
            $this->error = $e->getMessage();

            return null;
        }

        return $this->outcome = $outcome;
    }
}
