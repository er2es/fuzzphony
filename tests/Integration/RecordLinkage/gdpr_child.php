<?php

declare(strict_types=1);

// A child process of GdprTest::testForgetDecideAndDedupeRunConcurrently() (argument: the role: dedupe, decide or forget).
require dirname(__DIR__, 3) . '/vendor/autoload.php';

Fuzzphony\Tests\Integration\RecordLinkage\GdprTest::child($argv[1] ?? '');
