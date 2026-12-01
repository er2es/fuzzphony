<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection as Dbal;
use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\LinkQuery;

/**
 * The tenant sample of /linkage/security: the facts of the tenant-scoped profile `tenant_person` (index `lk_tenant_people`, tenant =
 * company_id, mother_name granted to ROLE_HR, not compared), read through the library's public calls. The tenant of a returned key is looked up in the
 * demo's own table afterwards (a demo-only read), to show that no row of the other company came back.
 */
final readonly class TenantSample
{
    public const string PROFILE = 'tenant_person';
    /** The index field granted to ROLE_HR (searchable, never compared: linkage refuses a compared `granted` field). */
    public const string HIDDEN = 'mother_name';

    public function __construct(private Linker $linker, private Dbal $dbal) {}

    /** True once the table exists and has rows (a stack with DEMO_LINKAGE=0, or an old volume, has none). */
    public function available(): bool
    {
        try {
            return (int) $this->dbal->fetchOne('SELECT count(*) FROM public.lk_tenant_person') > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * One person with at least one duplicate in each company: the key and the probe made of its values.
     *
     * @return array<int, array{key: int, hiddenValue: string, probe: array<string, string>, rows: int, name: string}>
     */
    public function subjects(): array
    {
        $out = [];
        foreach ($this->dbal->fetchAllAssociative('SELECT company_id, count(*) AS n FROM public.lk_tenant_person GROUP BY company_id ORDER BY company_id') as $c) {
            $row = $this->dbal->fetchAssociative(
                "SELECT p.id, p.name, p.birth_date::text AS birth_date, p.birth_place, p.mother_name, p.tax_id FROM public.lk_tenant_person p
                 WHERE p.company_id = :c AND p.mother_name IS NOT NULL AND p.mother_name <> '' AND p.birth_place IS NOT NULL
                   AND (SELECT count(*) FROM public.lk_tenant_person q WHERE q.entity_id = p.entity_id) >= 2
                 ORDER BY p.id LIMIT 1",
                ['c' => $c['company_id']],
            );
            if ($row !== false) {
                $out[(int) $c['company_id']] = [
                    'key' => (int) $row['id'], 'hiddenValue' => (string) $row['mother_name'], 'rows' => (int) $c['n'], 'name' => (string) $row['name'],
                    'probe' => array_filter(['name' => $row['name'], 'birth_date' => $row['birth_date'], 'birth_place' => $row['birth_place'], 'tax_id' => $row['tax_id']], static fn($v): bool => $v !== null && $v !== ''),
                ];
            }
        }

        return $out;
    }

    /** The call as the current viewer (the application's Security user: its company is the tenant, its roles decide the fields). */
    public function asViewer(): LinkQuery
    {
        return $this->linker->profile(self::PROFILE)->limit(8)->includeNonMatches();
    }

    /** The call as the operator of one company (system actor scoped to the tenant: no roles, every field, no rate limit, nothing logged). */
    public function asOperator(int $tenant): LinkQuery
    {
        return $this->linker->profile(self::PROFILE)->asSystem()->forTenant($tenant)->unlogged()->limit(8)->includeNonMatches();
    }

    /** @param \Closure(): mixed $call @return array{ok: bool, value: mixed, error: string|null, message: string|null} */
    public function attempt(\Closure $call): array
    {
        try {
            return ['ok' => true, 'value' => $call(), 'error' => null, 'message' => null];
        } catch (FuzzphonyException $e) {
            return ['ok' => false, 'value' => null, 'error' => (new \ReflectionClass($e))->getShortName(), 'message' => $e->getMessage()];
        }
    }

    /** The explain() of the library on this profile: refused on a tenant-scoped index, and said so. */
    public function explainRefusal(array $probe): array
    {
        return $this->attempt(fn(): mixed => $this->linker->explain(self::PROFILE, $probe));
    }

    /**
     * The company of every key (a demo-only read of the table behind the index).
     *
     * @param list<int|string> $keys
     *
     * @return array<int, int> key => company id
     */
    public function tenants(array $keys): array
    {
        $ids = array_values(array_unique(array_map('intval', $keys)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->dbal->fetchAllAssociative('SELECT id, company_id FROM public.lk_tenant_person WHERE id IN (' . implode(', ', $ids) . ')') as $r) {
            $out[(int) $r['id']] = (int) $r['company_id'];
        }

        return $out;
    }

    /** The row count of a company (what the cluster and review sections draw from). */
    public function rows(int $tenant): int
    {
        return (int) $this->dbal->fetchOne('SELECT count(*) FROM public.lk_tenant_person WHERE company_id = :c', ['c' => $tenant]);
    }
}
