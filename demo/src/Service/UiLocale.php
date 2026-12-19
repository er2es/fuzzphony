<?php

declare(strict_types=1);

namespace App\Service;

/**
 * The language of the interface (not of the search: every index keeps its own analyzer). One of LOCALES, chosen without a cookie or a session so a page
 * stays cacheable and Turbo needs nothing special: the `hl` query parameter wins (not `lang`: the Languages page uses that for the language of the products), else the X-Fuzzphony-Lang header (assets/resilience.js adds the visitor's saved choice to every request of the page), else English. The browser's Accept-Language is deliberately ignored. Every answer says `Vary: X-Fuzzphony-Lang`.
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
        'view_name', 'view_save', 'view_rename', 'view_delete', 'view_untitled', 'view_search', 'view_category',
    ];

    public const string HEADER = 'X-Fuzzphony-Lang';

    /** The language of a request: the `hl` parameter, else the header the page's script sends with the visitor's saved choice, else English. The browser's own Accept-Language is NOT read: Hungarian only when chosen. */
    public static function resolve(?string $param, ?string $header): string
    {
        foreach ([$param, $header] as $candidate) {
            if ($candidate !== null && isset(self::LOCALES[$candidate])) {
                return $candidate;
            }
        }

        return self::DEFAULT;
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
