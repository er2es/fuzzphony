<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Privacy;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Schema\Statement;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Dedupe\RowFingerprints;

/**
 * @internal (experimental) The application secret mixed into the erasure digest (GDPR review M3): sha256(salt || pepper || tenant ||
 * 0x1f || key). The salt lives in the database; the pepper does not (bundle: `fuzzphony.linkage.pepper`, default the kernel secret),
 * so a copy of the database alone cannot brute-force small integer keys from the block list. The database keeps a check value
 * (meta row `pepper_check`, written by the admin side on first use): a changed pepper would silently stop matching the block list and
 * bring erased people back, so it is refused instead. Without a pepper (plain PHP that passes none) the digest is the salted one and
 * the doctor warns.
 *
 * The derived key only ever travels as a bound parameter (never in statement text: that reaches log_statement, the slow-query log,
 * pg_stat_activity and auto_explain); every statement that uses salt() passes params() with it.
 */
final readonly class Pepper
{
    public const string CHECK = 'pepper_check';
    /** The default name of the bound parameter that holds the derived key. */
    public const string PARAM = 'fzpp';

    private string $key;

    public function __construct(#[\SensitiveParameter] string $secret = '')
    {
        $this->key = $secret === '' ? '' : hash_hmac('sha256', 'fuzzphony-linkage-erasure', $secret);
    }

    public function isSet(): bool
    {
        return $this->key !== '';
    }

    /**
     * The salt-and-pepper bytea expression for Fingerprint::digestSql(). The derived key is the bound parameter $param (hex); the statement
     * that holds the expression passes params($param) along with its own parameters.
     */
    public function salt(Names $names, string $param = self::PARAM): string
    {
        return $this->key === '' ? RowFingerprints::salt($names) : sprintf("(%s || decode(:%s, 'hex'))", RowFingerprints::salt($names), $param);
    }

    /** @return array<string, string> the parameter salt() names: empty without a pepper */
    public function params(string $param = self::PARAM): array
    {
        return $this->key === '' ? [] : [$param => $this->key];
    }

    /**
     * Stores the check value on first use ($write) and compares it: null when the pepper is the one the block list was made with.
     */
    public function problem(Connection $c, Names $names, bool $write = false): ?string
    {
        $meta = $names->linkageMeta();
        $check = $this->checkSql($names);
        $params = $this->params();
        if ($write) {
            $c->execute(sprintf('INSERT INTO %s (name, value) VALUES (:n, %s) ON CONFLICT (name) DO NOTHING', $meta, $check), ['n' => self::CHECK] + $params);
        }
        // an int, not a boolean: a false column value reads as "no row"
        $same = $c->fetchValue(sprintf('SELECT CASE WHEN value = %s THEN 1 ELSE 0 END FROM %s WHERE name = :n', $check, $meta), ['n' => self::CHECK] + $params);

        return $same !== null && Coerce::int($same) === 0 ? 'the linkage pepper (fuzzphony.linkage.pepper) is not the one the erasure block list was made with: erased keys would no longer be recognised; restore the previous secret (up to 1.1.7 the default was the kernel secret: pepper: "%kernel.secret%")' : null;
    }

    /** The check value: sha256(salt || pepper || 'check'). */
    private function checkSql(Names $names): string
    {
        return sprintf("sha256(%s || convert_to('check', 'UTF8'))", $this->salt($names));
    }

    /** The schema statement that stores the check value (the admin that applies the schema writes it; the secret is a bound parameter). */
    public function checkStatement(Names $names): Statement
    {
        return new Statement(
            sprintf("INSERT INTO %s (name, value) VALUES ('%s', %s) ON CONFLICT (name) DO NOTHING", $names->linkageMeta(), self::CHECK, $this->checkSql($names)),
            'Store the check value of the linkage pepper (the secret itself is never part of SQL text)',
            params: $this->params(),
        );
    }

    /**
     * Fail closed for a forget (GDPR review M3b): while no check value exists the block list could be started under any secret, and a
     * later forget under another one would leave the earlier entries unrecognised. This stores the check value when it is missing, and
     * refuses when the connection cannot write it (the worker role cannot: the admin stores it with `fuzzphony:schema --apply`, the
     * first dedupe run, an import or a forget run as admin). Then it compares like assert().
     *
     * @throws InvalidConfiguration no check value and no way to store it, or another pepper than the block list's
     */
    public function ensure(Connection $c, Names $names): void
    {
        $meta = $names->linkageMeta();
        if ($c->fetchValue(sprintf('SELECT EXISTS (SELECT 1 FROM %s WHERE name = :n)', $meta), ['n' => self::CHECK]) !== true) {
            if ($c->fetchValue('SELECT has_table_privilege(:m, :p)', ['m' => $meta, 'p' => 'INSERT']) !== true) {
                throw new InvalidConfiguration('The erasure block list has no pepper check value yet and this database role cannot store it, so the key would be listed under a secret nothing can verify: run `bin/console fuzzphony:schema --apply` (or a dedupe run, or this forget) as the admin role once.');
            }
            $this->problem($c, $names, true);
        }
        $this->assert($c, $names);
    }

    /** @throws InvalidConfiguration a pepper other than the one the block list was made with */
    public function assert(Connection $c, Names $names, bool $write = false): void
    {
        $problem = $this->problem($c, $names, $write);
        if ($problem !== null) {
            throw new InvalidConfiguration(ucfirst($problem) . '.');
        }
    }
}
