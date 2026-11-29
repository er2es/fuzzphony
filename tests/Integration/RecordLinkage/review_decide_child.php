<?php

declare(strict_types=1);

// The child process of ReviewDecisionTest::testConcurrentWritersKeepOneValidChain() (argument: the worker number).
require dirname(__DIR__, 3) . '/vendor/autoload.php';

Fuzzphony\Tests\Integration\RecordLinkage\ReviewDecisionTest::child((int) ($argv[1] ?? 0));
