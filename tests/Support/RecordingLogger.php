<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Support;

use Psr\Log\AbstractLogger;

/** Keeps "level: message {context json}" lines for assertions. */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $lines = [];

    #[\Override]
    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        $this->lines[] = (is_string($level) ? $level : get_debug_type($level)) . ': ' . $message . ' ' . json_encode($context);
    }
}
