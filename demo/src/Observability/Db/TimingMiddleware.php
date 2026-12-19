<?php

declare(strict_types=1);

namespace App\Observability\Db;

use App\Observability\RequestTelemetry;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/** Times every statement of the request into RequestTelemetry (the text of a statement is never kept). */
#[AsMiddleware]
final readonly class TimingMiddleware implements Middleware
{
    public function __construct(private RequestTelemetry $telemetry) {}

    #[\Override]
    public function wrap(Driver $driver): Driver
    {
        $telemetry = $this->telemetry;

        return new class ($driver, $telemetry) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly RequestTelemetry $telemetry)
            {
                parent::__construct($driver);
            }

            #[\Override]
            public function connect(array $params): Connection
            {
                $telemetry = $this->telemetry;

                return new class (parent::connect($params), $telemetry) extends AbstractConnectionMiddleware {
                    public function __construct(Connection $connection, private readonly RequestTelemetry $telemetry)
                    {
                        parent::__construct($connection);
                    }

                    #[\Override]
                    public function prepare(string $sql): Statement
                    {
                        $telemetry = $this->telemetry;

                        return new class (parent::prepare($sql), $telemetry) extends AbstractStatementMiddleware {
                            public function __construct(Statement $statement, private readonly RequestTelemetry $telemetry)
                            {
                                parent::__construct($statement);
                            }

                            #[\Override]
                            public function execute(): Result
                            {
                                $start = hrtime(true);
                                try {
                                    return parent::execute();
                                } finally {
                                    $this->telemetry->db($start);
                                }
                            }
                        };
                    }

                    #[\Override]
                    public function query(string $sql): Result
                    {
                        $start = hrtime(true);
                        try {
                            return parent::query($sql);
                        } finally {
                            $this->telemetry->db($start);
                        }
                    }

                    #[\Override]
                    public function exec(string $sql): int|string
                    {
                        $start = hrtime(true);
                        try {
                            return parent::exec($sql);
                        } finally {
                            $this->telemetry->db($start);
                        }
                    }
                };
            }
        };
    }
}
