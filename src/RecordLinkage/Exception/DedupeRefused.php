<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Exception;

use Fuzzphony\Core\Exception\FuzzphonyException;

/** @internal (experimental) A dedupe run that cannot start: another run of the profile and tenant is running, an unfinished run waits for --resume or --restart, the tables are missing. */
final class DedupeRefused extends \RuntimeException implements FuzzphonyException {}
