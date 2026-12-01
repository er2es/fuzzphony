<?php

declare(strict_types=1);

namespace App\Linkage;

use App\Service\PrivacyDesk;
use Fuzzphony\Core\Exception\FuzzphonyException;

/**
 * The Privacy tab: the subject report, the dry run and the erasure of one key, the audit log and the status strip. Each read is empty
 * unless the tab is open; a library refusal is kept as the error of the page (`error()`), not thrown into the render.
 */
final class PrivacyView
{
    private ?string $error = null;

    public function __construct(private readonly PrivacyDesk $desk) {}

    public function error(): ?string
    {
        return $this->error;
    }

    /** The key as an id: digits only, and short enough for a bigint. */
    public function key(string $text): ?int
    {
        $text = trim($text);

        return ctype_digit($text) && strlen($text) < 18 ? (int) $text : null;
    }

    /** @return array<string, int> */
    public function chips(string $profile): array
    {
        return $this->desk->privacyChips($profile);
    }

    /** @return array<string, mixed>|null */
    public function subject(string $profile, int $key): ?array
    {
        return $this->guard(fn(): array => $this->desk->subject($profile, $key));
    }

    /** @return array<string, mixed>|null */
    public function dryRun(string $profile, int $key): ?array
    {
        return $this->guard(fn(): array => $this->desk->forget($profile, $key, true));
    }

    /** @return array<string, mixed>|null the real erasure (the caller checked DEMO_ALLOW_FORGET) */
    public function erase(string $profile, int $key): ?array
    {
        return $this->guard(fn(): array => $this->desk->forget($profile, $key, false));
    }

    /** @return array{rows: list<array<string, mixed>>, verdict: string, ok: bool} */
    public function audit(string $profile): array
    {
        return $this->desk->audit($profile);
    }

    /** @return array<string, mixed> */
    public function status(string $profile): array
    {
        return $this->desk->privacyStatus($profile);
    }

    /**
     * @param \Closure(): array<string, mixed> $read
     *
     * @return array<string, mixed>|null
     */
    private function guard(\Closure $read): ?array
    {
        try {
            return $read();
        } catch (FuzzphonyException $e) {
            $this->error = $e->getMessage();

            return null;
        }
    }
}
