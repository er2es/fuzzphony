<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Contracts\Translation\TranslatorInterface;

/** The strings the scripts show (toasts, banners, dialogs): the `js.*` keys of the catalogue, handed to the page as JSON (templates/base.html.twig). */
final readonly class UiStrings
{
    public function __construct(private TranslatorInterface $translator) {}

    /** @return array<string, string> */
    public function js(): array
    {
        $out = [];
        foreach (UiLocale::JS_KEYS as $key) {
            $out[$key] = $this->translator->trans('js.' . $key);
        }

        return $out;
    }
}
