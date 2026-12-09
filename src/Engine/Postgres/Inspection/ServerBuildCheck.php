<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres\Inspection;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Support\Coerce;

/**
 * @internal The doctor's "Server build" check: PostgreSQL built against musl (the official `-alpine` images) ranks a common word
 * 20-40 times slower than a glibc build (docs/benchmarks.md#use-a-glibc-postgresql-image-not--alpine), so it is a warning, not an error.
 */
final readonly class ServerBuildCheck
{
    public const string NAME = 'Server build';

    public function __construct(private Connection $probe) {}

    public function check(): Check
    {
        $version = Coerce::str($this->probe->fetchValue('SELECT version()'));
        if (stripos($version, 'musl') === false) {
            return Check::ok(self::NAME, 'not a musl build');
        }

        return Check::warning(
            self::NAME,
            'this PostgreSQL is built against musl (an -alpine image): ranking a common word is 20-40 times slower than on glibc',
            'run a glibc image (postgres:17, -bookworm); see docs/benchmarks.md#use-a-glibc-postgresql-image-not--alpine',
        );
    }
}
