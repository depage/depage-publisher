<?php

/**
 * Bootstrap for the publisher tests.
 *
 * The publisher package depends on the extracted depage/db and depage/fs
 * packages, which are loaded through the composer autoloader. The
 * framework autoloader of depage-cms is deliberately not used here: it
 * defines DEPAGE_PATH and friends from the command line arguments and
 * exits when --dp-path is missing. Instead the two publisher classes
 * are required explicitly below.
 **/

require_once(__DIR__ . '/../vendor/autoload.php');

require_once(__DIR__ . '/../Publisher.php');
require_once(__DIR__ . '/../Exceptions/PublisherException.php');

/**
 * Returns the given test configuration entry.
 *
 * An environment variable of the same name wins over the entry in
 * Tests/PhpUnit.xml, so the suite can be pointed at a different database
 * server without editing any file.
 */
function depage_test_setting(string $name): string
{
    $value = getenv($name);

    if ($value !== false) {
        return $value;
    }

    return $GLOBALS[$name] ?? '';
}

/**
 * Connects to the test database and returns the Depage\Db\Pdo wrapper.
 *
 * Returns null when the connection fails, so that tests requiring a database
 * can skip themselves instead of failing on machines without one.
 */
function depage_test_pdo(string $prefix = 'dp'): ?\Depage\Db\Pdo
{
    static $pdo = null;
    static $failed = false;

    if ($pdo !== null) {
        return $pdo;
    }

    if ($failed) {
        return null;
    }

    try {
        $pdo = new \Depage\Db\Pdo(
            depage_test_setting('DB_DSN'),
            depage_test_setting('DB_USER'),
            depage_test_setting('DB_PASSWD'),
            ['prefix' => $prefix],
        );

        // Depage\Db\Pdo connects lazily, so force a connection here to detect
        // an unavailable database instead of failing on the first query
        $pdo->query("SELECT 1");
    } catch (\Throwable $e) {
        $failed = true;
        $pdo = null;
        return null;
    }

    return $pdo;
}
