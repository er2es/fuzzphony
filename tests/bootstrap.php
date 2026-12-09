<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

// The namespaced hrtime() override must exist before any test runs the handler (random order).
require_once __DIR__ . '/Unit/Bundle/Messenger/ScriptedHrtime.php';
