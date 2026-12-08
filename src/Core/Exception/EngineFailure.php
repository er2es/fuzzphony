<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Exception;

use Fuzzphony\Core\Support\SanitizedError;

final class EngineFailure extends \RuntimeException implements FuzzphonyException
{
    /**
     * Runs the operation; a database failure (PDOException) becomes an EngineFailure with the class and SQLSTATE only (the driver's message can carry row values).
     * Fuzzphony's own exceptions and PHP Errors pass through.
     *
     * @template T
     *
     * @param \Closure(): T $operation
     *
     * @return T
     */
    public static function around(string $operation, \Closure $run, ?string $hint = null): mixed
    {
        try {
            return $run();
        } catch (\PDOException $e) {
            throw self::wrap($operation, $e, $hint);
        }
    }

    /** @param bool $driverMessage the message of the previous exception instead of its class and SQLSTATE: only for SQL Fuzzphony generated itself (never a row value in it) */
    public static function wrap(string $operation, \Throwable $previous, ?string $hint = null, bool $driverMessage = false): self
    {
        return new self(
            sprintf('Fuzzphony %s failed: %s%s', $operation, $driverMessage ? $previous->getMessage() : \Fuzzphony\Core\Support\ErrorSummary::describe($previous), $hint !== null ? "\nHint: " . $hint : ''),
            0,
            $driverMessage ? $previous : SanitizedError::of($previous),
            $operation,
            $hint,
        );
    }

    public function __construct(string $message = '', int $code = 0, ?\Throwable $previous = null, public readonly ?string $operation = null, public readonly ?string $hint = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
