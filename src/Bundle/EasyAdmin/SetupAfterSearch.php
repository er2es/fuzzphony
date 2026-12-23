<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\EasyAdmin;

use Fuzzphony\Core\Definition\IndexDefinition;
use Psr\Log\LoggerInterface;

/**
 * @internal While developing: the index of a controller that has just been written is made once the response of its first search is sent
 * (kernel.terminate). EasyAdmin's own search has answered that one, so nobody waits for an index.
 */
final class SetupAfterSearch
{
    /** About a second. A larger table waits for the command: a server that cannot finish a response early would keep the browser waiting. */
    private const int ROWS = 10_000;

    private ?IndexDefinition $index = null;

    public function __construct(private readonly AdminIndexSetup $setup, private readonly ?LoggerInterface $logger = null) {}

    public function later(IndexDefinition $index): void
    {
        $this->index = $index;
    }

    public function __invoke(): void
    {
        $index = $this->index;
        $this->index = null;
        if ($index === null) {
            return;
        }
        try {
            if (!$this->setup->small($index, self::ROWS)) {
                $this->logger?->notice('The index "{index}" is not made by itself (a large table, or another process is making it): run bin/console fuzzphony:easyadmin --apply.', ['index' => $index->name]);
            }
        } catch (\Throwable $e) {
            $this->logger?->warning('The index "{index}" could not be made: EasyAdmin\'s own search goes on answering.', ['index' => $index->name, 'exception' => $e]);
        }
    }
}
