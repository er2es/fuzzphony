<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\EasyAdmin;

use Fuzzphony\Core\Inspection\Check;

/**
 * @internal The bridge searches the properties EasyAdmin searches for the user, and no other. Before 4.29.18 and 5.10.4 EasyAdmin itself
 * searched the fields hidden from the user by setPermission() (GHSA-x7m7-8grf-r6m2), so those versions deserve a warning.
 */
final class VersionCheck
{
    private const string NAME = 'EasyAdmin version';

    /** @param string $version as Composer normalises it (5.10.4.0), or a branch */
    public static function of(string $version): Check
    {
        $old = preg_match('/^\d/', $version) === 1
            && (version_compare($version, '4.29.18', '<') || (version_compare($version, '5.0', '>=') && version_compare($version, '5.10.4', '<')));

        return $old
            ? Check::warning(self::NAME, sprintf('EasyAdmin %s also searches the fields it hides from the user (setPermission()), so a search can reveal what they contain.', $version), 'composer update easycorp/easyadmin-bundle (4.29.18, 5.10.4 or later)')
            : Check::ok(self::NAME, $version === '' ? 'installed' : $version);
    }
}
