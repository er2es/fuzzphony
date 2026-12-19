<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\CategoryStyle;
use App\Service\Erp;
use Fuzzphony\Core\Search\Hit;
use App\Service\SettingHelp;
use App\Service\TuneDefaults;
use App\Service\UiLocale;
use App\Service\UiStrings;
use App\Service\Version;
use Twig\Attribute\AsTwigFunction;

/** Template helpers of the interface: the tile (drawing and colour) of a category, the version for the footer, the help of a Tune control. */
final readonly class InterfaceExtension
{
    public function __construct(private CategoryStyle $categories, private Version $version, private SettingHelp $help, private UiStrings $strings) {}

    /** @return array{icon: string, hue: int} */
    #[AsTwigFunction('category_style')]
    public function categoryStyle(string $category): array
    {
        return $this->categories->of($category);
    }

    /** The version of Fuzzphony for the footer (see Version). */
    #[AsTwigFunction('fuzzphony_version')]
    public function fuzzphonyVersion(): string
    {
        return $this->version->label();
    }

    /** @return array<string, string> the strings the scripts show, in the language of the request (JSON for the page, see UiStrings) */
    #[AsTwigFunction('ui_strings')]
    public function uiStrings(): array
    {
        return $this->strings->js();
    }

    /** @return array<string, string> the languages of the interface: code => the language's name in itself */
    #[AsTwigFunction('ui_locales')]
    public function uiLocales(): array
    {
        return UiLocale::LOCALES;
    }

    /** The address with its `lang` parameter set (the footer's language links work without JavaScript). */
    #[AsTwigFunction('with_lang')]
    public function withLang(string $uri, string $locale): string
    {
        return UiLocale::withLang($uri, $locale);
    }

    /** Whether a control of the Tune page still has its starting value (the reset button is shown while it has not). */
    #[AsTwigFunction('setting_is_default')]
    public function settingIsDefault(string $key, float|int|bool|string $value): bool
    {
        return TuneDefaults::isDefault($key, $value);
    }

    /**
     * The info tooltip text of a control of the Tune page (see SettingHelp).
     *
     * @return array{what: \Twig\Markup, example: \Twig\Markup, config: ?string, url: ?string}
     */
    #[AsTwigFunction('setting_help')]
    public function settingHelp(string $key): array
    {
        return $this->help->get($key) ?? throw new \LogicException(sprintf('No help text for the setting "%s".', $key));
    }

    /** @return array{title: string, sub: string, label: string} the row of an ERP hit, from Hit::$data (the ERP page) */
    #[AsTwigFunction('erp_row')]
    public function erpRow(Hit $hit): array
    {
        return Erp::describe($hit);
    }

    /** @return list<string> the "found in ..." lines of an ERP hit, from Hit::$matches */
    /** @return list<array{label: string, html: string}> */
    #[AsTwigFunction('erp_lines')]
    public function erpLines(Hit $hit): array
    {
        return Erp::matchLines($hit);
    }

    #[AsTwigFunction('erp_reasons')]
    public function erpReasons(Hit $hit, string $query = '', bool $strict = false, string $city = ''): array
    {
        return Erp::reasons($hit, $query, $strict, $city);
    }
}
