<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Database;

final readonly class PdoConnection implements Connection
{
    /**
     * pdo_pgsql prepares every statement on the server (Parse), executes it and drops it again (DEALLOCATE): three round
     * trips for one SELECT. Fuzzphony's statements run once each, so they are sent in one call instead (same server-side
     * parameter handling, same results). Set per statement: the attribute is read when PDO prepares, and the application's
     * own statements on this PDO are left as they are. Any other driver is left alone.
     *
     * @var array<int, bool>
     */
    private array $prepareOptions;

    public function __construct(private \PDO $pdo)
    {
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->prepareOptions = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'pgsql' ? [\Pdo\Pgsql::ATTR_DISABLE_PREPARES => true] : [];
    }

    public static function fromDsn(#[\SensitiveParameter] string $dsn, ?string $user = null, #[\SensitiveParameter] ?string $password = null): self
    {
        return new self(new \PDO($dsn, $user, $password));
    }

    #[\Override]
    public function fetchAll(string $sql, array $params = []): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->run($sql, $params)->fetchAll(\PDO::FETCH_ASSOC);

        return $rows;
    }

    #[\Override]
    public function fetchValue(string $sql, array $params = []): mixed
    {
        $value = $this->run($sql, $params)->fetchColumn();

        return $value === false ? null : $value;
    }

    #[\Override]
    public function execute(string $sql, array $params = []): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    #[\Override]
    public function inTransaction(): bool
    {
        return $this->pdo->inTransaction();
    }

    #[\Override]
    public function transactional(callable $callback): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $callback($this);
        }

        $this->pdo->beginTransaction();
        try {
            $result = $callback($this);
            $this->pdo->commit();

            return $result;
        } catch (\Throwable $e) {
            try {
                $this->pdo->rollBack();
            } catch (\Throwable) {
                // a lost connection: the callback's failure is the one to report, the server rolled the transaction back
            }

            throw $e;
        }
    }

    /** @param array<string, scalar|null> $params */
    private function run(string $sql, array $params): \PDOStatement
    {
        $statement = $this->pdo->prepare($sql, $this->prepareOptions);
        foreach ($params as $name => $value) {
            $statement->bindValue(':' . ltrim($name, ':'), $value, match (true) {
                is_bool($value) => \PDO::PARAM_BOOL,
                is_int($value) => \PDO::PARAM_INT,
                $value === null => \PDO::PARAM_NULL,
                default => \PDO::PARAM_STR,
            });
        }
        $statement->execute();

        return $statement;
    }
}
