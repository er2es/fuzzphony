<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Exception;

use Fuzzphony\Core\Exception\FuzzphonyException;

/**
 * @experimental Public, but without a BC promise until declared stable. A lookup on a profile that has no trained weights (for the lookup's tenant, on a tenant-scoped index), or
 * whose stored weights no longer fit the profile's comparators. The message names the profile and the command, never a tenant or a value.
 */
final class LinkageNotTrained extends \RuntimeException implements FuzzphonyException
{
    public static function forProfile(string $profile, bool $tenantScoped): self
    {
        return new self(sprintf(
            'Linkage profile "%s" has no trained weights%s: run "bin/console fuzzphony:linkage:train %s"%s.',
            $profile,
            $tenantScoped ? ' for this tenant' : '',
            $profile,
            $tenantScoped ? ' --tenant=<tenant>' : '',
        ));
    }

    /** @param list<string> $problems what does not fit (field and level names, no values) */
    public static function stale(string $profile, array $problems): self
    {
        return new self(sprintf('The trained weights of linkage profile "%s" do not fit the profile (%s): run "bin/console fuzzphony:linkage:train %s" again.', $profile, implode('; ', $problems), $profile));
    }
}
