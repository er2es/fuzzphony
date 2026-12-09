<?php

declare(strict_types=1);

namespace App\Service;

/** PlaceTool over the console commands, run in this process (the configured profiles' locales and gazetteer paths are the commands' defaults). */
final readonly class ConsolePlaceTool implements PlaceTool
{
    public function __construct(private ConsoleRunner $console) {}

    #[\Override]
    public function check(string $file): array
    {
        [$code, $text] = $this->console->run(['command' => 'fuzzphony:linkage:places:check', 'file' => $file, '--format' => 'json']);

        return self::parseCheck($code, $text);
    }

    /** The console's JSON answer, null when it is not valid JSON. */
    private static function decode(string $text): mixed
    {
        try {
            return json_decode(trim($text), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }

    /** @return array{ok: bool, rows: int, names: int, fingerprint: string, warnings: list<string>, problems: list<string>} */
    public static function parseCheck(int $code, string $text): array
    {
        $out = ['ok' => false, 'rows' => 0, 'names' => 0, 'fingerprint' => '', 'warnings' => [], 'problems' => []];
        $json = self::decode($text);
        if (!is_array($json)) {
            $out['problems'] = ['The gazetteer check did not answer.'];

            return $out;
        }
        if ($code !== 0 || isset($json['error'])) {
            $violations = is_array($json['violations'] ?? null) ? array_map(static fn(mixed $v): string => is_scalar($v) ? (string) $v : '', $json['violations']) : [];
            $out['problems'] = array_values(array_filter($violations)) ?: [is_string($json['error'] ?? null) ? $json['error'] : 'The file is not a valid gazetteer.'];

            return $out;
        }

        return [
            'ok' => true, 'rows' => (int) ($json['rows'] ?? 0), 'names' => (int) ($json['names'] ?? 0), 'fingerprint' => (string) ($json['fingerprint'] ?? ''),
            'warnings' => is_array($json['warnings'] ?? null) ? array_values(array_map(static fn(mixed $w): string => is_scalar($w) ? (string) $w : '', $json['warnings'])) : [], 'problems' => [],
        ];
    }

    #[\Override]
    public function compare(array $pairs): array
    {
        if ($pairs === []) {
            return [];
        }
        $args = array_map(static fn(array $p): string => str_replace('|', ' ', $p[0]) . '|' . str_replace('|', ' ', $p[1]), $pairs);
        [$code, $text] = $this->console->run(['command' => 'fuzzphony:linkage:places:compare', '--pair' => $args, '--format' => 'json']);

        return self::parseCompare($code, $text);
    }

    /** @return list<array{a: string, b: string, without: array{level: string, similarity: float}, with: array{level: string, similarity: float}, a_id: ?string, b_id: ?string, a_label: ?string, b_label: ?string}> */
    public static function parseCompare(int $code, string $text): array
    {
        $json = self::decode($text);
        if ($code !== 0 || !is_array($json) || !is_array($json['pairs'] ?? null)) {
            return [];
        }
        /** @var list<array{a: string, b: string, without: array{level: string, similarity: float}, with: array{level: string, similarity: float}, a_id: ?string, b_id: ?string, a_label: ?string, b_label: ?string}> $rows */
        $rows = array_values($json['pairs']);

        return $rows;
    }
}
