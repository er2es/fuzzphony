<?php

declare(strict_types=1);

namespace App\Observability;

/**
 * A global cap on concurrent long-lived streams (Live changes in push mode): N lock files, a stream holds one flock for its whole life.
 * The kernel drops the lock when the process ends, so a crashed or killed FPM child can never leak a slot.
 */
final class StreamGate
{
    public function __construct(private readonly string $dir, private readonly int $cap) {}

    /** @return resource|null the handle to pass to release(), or null when every slot is taken */
    public function acquire()
    {
        if ($this->cap < 1 || (!is_dir($this->dir) && !@mkdir($this->dir, 0o777, true) && !is_dir($this->dir))) {
            return null;
        }
        for ($slot = 0; $slot < $this->cap; ++$slot) {
            $h = @fopen($this->dir . '/slot-' . $slot . '.lock', 'cb');
            if (false === $h) {
                continue;
            }
            if (flock($h, \LOCK_EX | \LOCK_NB)) {
                return $h;
            }
            fclose($h);
        }

        return null;
    }

    /** @param resource $handle */
    public function release($handle): void
    {
        flock($handle, \LOCK_UN);
        fclose($handle);
    }
}
