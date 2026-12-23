<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\EasyAdmin;

use Composer\InstalledVersions;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use Fuzzphony\Tests\Support\RestoresPhpHandlers;
use PHPUnit\Framework\TestCase;

/**
 * Tests over the pages of a real EasyAdmin: the same application without the bridge (`off()`) and with it (`on()`), on one
 * database. The rows are created once for a class; a test that changes them says so with `rowsChanged()`.
 */
abstract class AdminTestCase extends TestCase
{
    use RestoresPhpHandlers;

    /** A schema of its own for Fuzzphony, in the applications configured with it. */
    public const string OWN_SCHEMA = 'ea_fuzzphony';

    /** @var array<string, AdminApp|\Throwable> */
    private static array $apps = [];
    private static bool $rows = false;

    /** What the class needs besides the rows: runs once, again after rowsChanged(). */
    protected static function prepare(): void {}

    protected static function off(): AdminApp
    {
        return self::app([]);
    }

    protected static function on(): AdminApp
    {
        return self::app(['easyadmin' => true]);
    }

    /** Both majors are supported; in a few places EasyAdmin's own answer differs between them. */
    protected static function easyAdmin4(): bool
    {
        return version_compare((string) InstalledVersions::getVersion('easycorp/easyadmin-bundle'), '5', '<');
    }

    /** @param array<string, mixed> $fuzzphony */
    protected static function app(array $fuzzphony, string $environment = 'prod'): AdminApp
    {
        $key = serialize([$fuzzphony, $environment]);
        if (!isset(self::$apps[$key])) {
            try {
                self::$apps[$key] = new AdminApp($fuzzphony, $environment);
            } catch (\Throwable $e) {
                self::$apps[$key] = $e; // a container that does not build is not built again for every test
            }
        }
        $app = self::$apps[$key];

        return $app instanceof AdminApp ? $app : throw $app;
    }

    protected static function database(): Connection
    {
        return PostgresTestCase::connect();
    }

    protected static function rowsChanged(): void
    {
        self::$rows = false;
    }

    #[\Override]
    protected function setUp(): void
    {
        if (!self::$rows) {
            AdminData::drop(self::database());
            AdminData::create(self::off());
            self::$rows = true;
            static::prepare();
        }
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        foreach (self::$apps as $app) {
            if ($app instanceof AdminApp) {
                $app->close();
            }
        }
        if (self::$apps !== []) { // whatever the last test has done to the rows: the next class finds nothing of this one
            AdminData::drop(self::database());
        }
        self::$apps = [];
        self::$rows = false;
    }
}
