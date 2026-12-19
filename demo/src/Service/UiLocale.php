<?php

declare(strict_types=1);

namespace App\Service;

/**
 * The language of the interface (not of the search: every index keeps its own analyzer). One of LOCALES, chosen without a cookie or a session so a page
 * stays cacheable and Turbo needs nothing special: the `hl` query parameter wins (not `lang`: the Languages page uses that for the language of the products) (a link that names its language, the footer switch without
 * JavaScript), else the Accept-Language header (assets/resilience.js adds the visitor's saved choice to every request of the page; a browser sends its own
 * list on a first visit), else English. Every answer says `Vary: Accept-Language`.
 */
final class UiLocale
{
    /** @var array<string, string> code => the language's name in itself */
    public const array LOCALES = ['en' => 'English', 'hu' => 'Magyar'];

    public const string DEFAULT = 'en';

    /** The keys the scripts read (assets/ui.js); every one is in every catalogue (tests/Unit/Demo/TranslationsTest.php). */
    public const array JS_KEYS = [
        'undo', 'undone', 'dismiss', 'retry', 'saving', 'rolled_back', 'undo_failed', 'row_deleted', 'row_saved', 'row_added', 'synonyms_saved',
        'offline', 'server_error', 'rate_limited', 'input_kept', 'copied', 'copy_failed', 'view_saved', 'view_renamed', 'view_deleted', 'view_none',
        'view_name', 'view_save', 'view_rename', 'view_delete', 'view_untitled',
    ];

    public static function resolve(?string $param, ?string $acceptLanguage): string
    {
        if ($param !== null && isset(self::LOCALES[$param])) {
            return $param;
        }

        return self::fromHeader($acceptLanguage ?? '');
    }

    /** The supported language with the highest q of an Accept-Language list (the first of equals); English when none is supported. */
    public static function fromHeader(string $header): string
    {
        $best = self::DEFAULT;
        $bestQ = 0.0;
        foreach (explode(',', $header) as $part) {
            $pieces = explode(';', trim($part));
            $tag = strtolower(trim($pieces[0]));
            $primary = explode('-', $tag)[0];
            $q = 1.0;
            foreach (array_slice($pieces, 1) as $param) {
                if (preg_match('/^\s*q\s*=\s*([0-9.]+)\s*$/i', $param, $m) === 1) {
                    $q = (float) $m[1];
                }
            }
            if (isset(self::LOCALES[$primary]) && $q > $bestQ) {
                $best = $primary;
                $bestQ = $q;
            }
        }

        return $best;
    }

    /** The address with `hl` set to a language (the footer switch's plain link; without JavaScript it is the whole switch). Other parameters keep their order; a fragment is dropped. */
    public static function withLang(string $uri, string $locale): string
    {
        $path = explode('#', $uri, 2)[0];
        [$base, $query] = array_pad(explode('?', $path, 2), 2, '');
        parse_str($query, $params);
        $params['hl'] = $locale;

        return $base . '?' . http_build_query($params);
    }
}
