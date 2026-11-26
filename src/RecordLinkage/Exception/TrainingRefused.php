<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Exception;

use Fuzzphony\Core\Exception\FuzzphonyException;

/** @internal (experimental) A training that cannot give sensible weights (too little data, no candidate pairs) or is already running. */
final class TrainingRefused extends \RuntimeException implements FuzzphonyException {}
