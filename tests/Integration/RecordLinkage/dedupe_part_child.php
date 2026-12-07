<?php

declare(strict_types=1);

// A child process of DedupeTest's parallel scoring tests (arguments: the partition i/N, optionally "fail": exit with code 3 at once, or "hang": sleep).
require dirname(__DIR__, 3) . '/vendor/autoload.php';

Fuzzphony\Tests\Integration\RecordLinkage\DedupeTest::partChild($argv[1] ?? '', ($argv[2] ?? '') === 'fail', ($argv[2] ?? '') === 'hang');
