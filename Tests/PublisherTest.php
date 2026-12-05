<?php

use PHPUnit\Framework\TestCase;

/**
 * Tests for the publisher class.
 *
 * The publisher copies files to the target and compares hashes to decide
 * whether the target needs an update. The tests that only publish files
 * run on a stub database and everywhere; the tests that track the
 * published state in the database need a real database and skip
 * themselves when none is reachable.
 **/
class PublisherTest extends TestCase
{
    protected ?\Depage\Db\Pdo $pdo = null;
    protected ?\Depage\Fs\Fs $fs = null;
    protected ?\Depage\Publisher\Publisher $publisher = null;

    protected string $source = "";
    protected string $target = "";

    // {{{ setUp()
    protected function setUp(): void
    {
        $this->source = __DIR__ . "/tmp/src/";
        $this->target = __DIR__ . "/tmp/target/";

        $this->rmr(__DIR__ . "/tmp/");

        mkdir($this->source, 0777, true);
        mkdir($this->target, 0777, true);
    }
    // }}}
    // {{{ tearDown()
    protected function tearDown(): void
    {
        $this->rmr(__DIR__ . "/tmp/");
    }
    // }}}

    // {{{ requireDatabase()
    /**
     * @brief requireDatabase
     *
     * connects to the test database, loads the publisher schema and builds
     * a publisher instance, skipping the test when no database is available
     *
     * @return void
     **/
    protected function requireDatabase()
    {
        $this->pdo = depage_test_pdo('publisher_test_proj_test');

        if ($this->pdo === null) {
            $this->markTestSkipped('no test database available');
        }

        $this->loadSchema();

        $this->fs = \Depage\Fs\Fs::factory($this->target);

        $this->publisher = new \Depage\Publisher\Publisher($this->pdo, $this->fs, 1);
    }
    // }}}
    // {{{ requireFilesystem()
    /**
     * @brief requireFilesystem
     *
     * builds a publisher on top of a local target directory. The
     * publisher asks the database whether a file needs an update, so
     * a stub pdo is used when no database is reachable: every file is
     * then treated as new, which is enough to exercise the publish and
     * hash comparison paths.
     *
     * @return void
     **/
    protected function requireFilesystem()
    {
        $this->fs = \Depage\Fs\Fs::factory($this->target);

        $this->pdo = depage_test_pdo('publisher_test_proj_test');

        if ($this->pdo === null) {
            // no database: use a stub pdo, the publisher will consider
            // every file new because it cannot look up the published hash
            $this->pdo = $this->stubPdo();
        } else {
            $this->loadSchema();
        }

        $this->publisher = new \Depage\Publisher\Publisher($this->pdo, $this->fs, 1);
    }
    // }}}
    // {{{ loadSchema()
    /**
     * @brief loadSchema
     *
     * @return void
     **/
    protected function loadSchema()
    {
        // the publisher addresses its tables as <prefix>_published_files and
        // is built with a pdo whose prefix ends in _proj_<project>, the same
        // way the cms clones the pdo before publishing. The schema files use
        // the _proj_PROJECTNAME_ placeholder, so the project segment is
        // resolved here and the prefix handed to the schema has to leave it
        // out, otherwise it would end up twice.
        $basePrefix = preg_replace('/_proj_[^_]*$/', '', $this->pdo->prefix);

        $schemaPdo = new \Depage\Db\Pdo(
            depage_test_setting('DB_DSN'),
            depage_test_setting('DB_USER'),
            depage_test_setting('DB_PASSWD'),
            ['prefix' => $basePrefix],
        );

        // the schema tracks applied versions in a comment on the table, so a
        // leftover table from an earlier run would make update() skip the
        // CREATE TABLE entirely
        foreach (["published_files", "published_urls"] as $table) {
            $schemaPdo->query("DROP TABLE IF EXISTS `{$basePrefix}_proj_test_$table`");
        }

        $schema = new \Depage\Db\Schema($schemaPdo);

        $schema->setReplace(
            function ($tableName) use ($basePrefix) {
                return str_replace("_proj_PROJECTNAME", "_proj_test", $basePrefix . $tableName);
            },
        );
        $schema->loadGlob(__DIR__ . "/../Sql/*.sql");
        $schema->update();

        // every test starts from an empty published state
        foreach (["published_files", "published_urls"] as $table) {
            $schemaPdo->query("TRUNCATE TABLE `{$basePrefix}_proj_test_$table`");
        }
    }
    // }}}
    // {{{ stubPdo()
    /**
     * @brief stubPdo
     *
     * builds a Depage\Db\Pdo without connecting, for tests that only need
     * the object for its constructor type hint
     *
     * @return \Depage\Db\Pdo
     **/
    protected function stubPdo()
    {
        $class = new ReflectionClass(\Depage\Db\Pdo::class);
        $pdo = $class->newInstanceWithoutConstructor();

        $prefix = $class->getProperty('prefix');
        $prefix->setValue($pdo, 'publisher_test');

        return $pdo;
    }
    // }}}
    // {{{ rmr()
    /**
     * @brief rmr
     *
     * @param string $path
     *
     * @return void
     **/
    protected function rmr($path)
    {
        if (is_dir($path)) {
            $scanDir = array_diff(scandir($path), ['.', '..']);

            foreach ($scanDir as $nested) {
                $this->rmr($path . '/' . $nested);
            }
            rmdir($path);
        } elseif (is_file($path)) {
            unlink($path);
        }
    }
    // }}}

    // {{{ testPublishString()
    public function testPublishString()
    {
        $this->requireFilesystem();

        $content = "testcontent";

        $this->publisher->publishString($content, "testString.txt", $updated);

        $this->assertFileExists($this->target . "testString.txt");
        $this->assertSame($content, file_get_contents($this->target . "testString.txt"));
        $this->assertTrue($updated);
    }
    // }}}
    // {{{ testPublishStringCreatesSubdirectories()
    public function testPublishStringCreatesSubdirectories()
    {
        $this->requireFilesystem();

        $this->publisher->publishString("testcontent", "subdir/testString.txt", $updated);

        $this->assertFileExists($this->target . "subdir/testString.txt");
        $this->assertTrue($updated);
    }
    // }}}
    // {{{ testPublishStringNoUpdateNeeded()
    public function testPublishStringNoUpdateNeeded()
    {
        $this->requireFilesystem();

        $this->publisher->publishString("content", "test.txt", $updated);
        $this->assertTrue($updated);

        // the content did not change, so the target is not updated
        $this->publisher->publishString("content", "test.txt", $updated);
        $this->assertFalse($updated);
    }
    // }}}
    // {{{ testPublishStringUpdateNeeded()
    public function testPublishStringUpdateNeeded()
    {
        $this->requireFilesystem();

        $this->publisher->publishString("old", "test.txt", $updated);
        $this->assertTrue($updated);

        $this->publisher->publishString("new", "test.txt", $updated);
        $this->assertTrue($updated);

        $this->assertSame("new", file_get_contents($this->target . "test.txt"));
    }
    // }}}

    // {{{ testPublishFile()
    public function testPublishFile()
    {
        $this->requireFilesystem();

        file_put_contents($this->source . "test.txt", "abcd");

        $this->publisher->publishFile($this->source . "test.txt", "testFile.txt", $updated);

        $this->assertFileEquals($this->source . "test.txt", $this->target . "testFile.txt");
        $this->assertTrue($updated);
    }
    // }}}
    // {{{ testPublishFileNoUpdateNeeded()
    public function testPublishFileNoUpdateNeeded()
    {
        $this->requireFilesystem();

        file_put_contents($this->source . "test.txt", "old");

        $this->publisher->publishFile($this->source . "test.txt", "test.txt", $updated);
        $this->assertTrue($updated);

        // the file did not change
        $this->publisher->publishFile($this->source . "test.txt", "test.txt", $updated);
        $this->assertFalse($updated);
    }
    // }}}
    // {{{ testPublishFileUpdateNeeded()
    public function testPublishFileUpdateNeeded()
    {
        $this->requireFilesystem();

        file_put_contents($this->source . "test.txt", "old");
        $this->publisher->publishFile($this->source . "test.txt", "test.txt", $updated);

        file_put_contents($this->source . "test.txt", "new");
        $this->publisher->publishFile($this->source . "test.txt", "test.txt", $updated);

        $this->assertTrue($updated);
        $this->assertSame("new", file_get_contents($this->target . "test.txt"));
    }
    // }}}

    // {{{ testPublishConnection()
    public function testPublishConnection()
    {
        $this->requireFilesystem();

        $this->assertTrue($this->publisher->testConnection());
    }
    // }}}
    // {{{ testUnavailablePublishConnection()
    public function testUnavailablePublishConnection()
    {
        $this->requireFilesystem();

        // replace the filesystem with one that cannot be reached, the
        // publisher has to wrap the failure in a PublisherException
        $fs = \Depage\Fs\Fs::factory("ftp://unknown:unknown@unknownserver.unknowndomain/nodir/");
        $publisher = new \Depage\Publisher\Publisher($this->stubPdo(), $fs, 1);

        try {
            $publisher->testConnection();
        } catch (\Depage\Publisher\Exceptions\PublisherException $e) {
            $this->addToAssertionCount(1);
            return;
        }

        $this->fail("Publisher Exception expected.");
    }
    // }}}

    // {{{ testGetPublishedFilesEmpty()
    public function testGetPublishedFilesEmpty()
    {
        $this->requireFilesystem();

        // without a database there is no published state
        $this->assertSame([], $this->publisher->getPublishedFiles());
    }
    // }}}
    // {{{ testGetLastPublishDateUnpublished()
    public function testGetLastPublishDateUnpublished()
    {
        $this->requireFilesystem();

        // a project that has never been published reports a date 100 years
        // in the past rather than null, so callers can compare unconditionally
        $date = $this->publisher->getLastPublishDate();

        $this->assertInstanceOf(\DateTime::class, $date);
        $this->assertLessThan(new \DateTime("-1 years"), $date);
    }
    // }}}
    // {{{ testGetLastPublishDateAfterPublish()
    public function testGetLastPublishDateAfterPublish()
    {
        $this->requireFilesystem();

        file_put_contents($this->source . "test.txt", "content");
        $this->publisher->publishFile($this->source . "test.txt", "test.txt", $updated);

        $this->assertGreaterThanOrEqual(new \DateTime("-1 minutes"), $this->publisher->getLastPublishDate());
    }
    // }}}

    // {{{ testGetPublishedFiles()
    public function testGetPublishedFiles()
    {
        $this->requireDatabase();

        file_put_contents($this->source . "test.txt", "content");
        $this->publisher->publishFile($this->source . "test.txt", "test.txt", $updated);

        $publishedFiles = $this->publisher->getPublishedFiles();

        $this->assertContains("test.txt", $publishedFiles);
        $this->assertNotContains("not-existant-file.txt", $publishedFiles);
    }
    // }}}
    // {{{ testGetLastPublishDate()
    public function testGetLastPublishDate()
    {
        $this->requireDatabase();

        file_put_contents($this->source . "test.txt", "content");
        $this->publisher->publishFile($this->source . "test.txt", "test.txt", $updated);

        // the database stores the publish date, so it is recent now
        $this->assertGreaterThanOrEqual(new \DateTime("-1 minutes"), $this->publisher->getLastPublishDate());
    }
    // }}}
    // {{{ testClearPublishedState()
    public function testClearPublishedState()
    {
        $this->requireDatabase();

        file_put_contents($this->source . "test.txt", "old");
        $this->publisher->publishFile($this->source . "test.txt", "test.txt", $updated);
        $this->assertTrue($updated);

        $this->publisher->clearPublishedState();

        // published state for file got reset -> so publishing file updates target
        $this->publisher->publishFile($this->source . "test.txt", "test.txt", $updated);
        $this->assertTrue($updated);
    }
    // }}}
    // {{{ testGetDeletedFiles()
    public function testGetDeletedFiles()
    {
        $this->requireDatabase();

        file_put_contents($this->source . "test.txt", "content");

        $this->publisher->publishFile($this->source . "test.txt", "test1.txt");
        $this->publisher->publishFile($this->source . "test.txt", "test2.txt");

        $this->publisher->resetPublishedState();

        $this->publisher->publishFile($this->source . "test.txt", "test1.txt");

        $filesToDelete = $this->publisher->getFilesToDelete();

        $this->assertNotContains("test1.txt", $filesToDelete);
        $this->assertContains("test2.txt", $filesToDelete);
    }
    // }}}
    // {{{ testUnpublishRemovedFiles()
    public function testUnpublishRemovedFiles()
    {
        $this->requireDatabase();

        file_put_contents($this->source . "test.txt", "content");

        $this->publisher->publishFile($this->source . "test.txt", "test1.txt");
        $this->publisher->publishFile($this->source . "test.txt", "test2.txt");

        $this->publisher->resetPublishedState();

        $this->publisher->publishFile($this->source . "test.txt", "test1.txt");

        $this->publisher->unpublishRemovedFiles();

        $this->assertFileExists($this->target . "test1.txt");
        $this->assertFileDoesNotExist($this->target . "test2.txt");
    }
    // }}}
    // {{{ testUpdateSchema()
    public function testUpdateSchema()
    {
        $this->requireDatabase();

        // the schema is loaded by requireDatabase() above, so the tables
        // exist; updateSchema() must be idempotent and leave the tables
        // usable. dropping them first proves that updateSchema() really
        // creates them again.
        $basePrefix = preg_replace('/_proj_[^_]*$/', '', $this->pdo->prefix);
        foreach (["published_files", "published_urls"] as $table) {
            $this->pdo->query("DROP TABLE IF EXISTS `{$basePrefix}_proj_test_$table`");
        }

        \Depage\Publisher\Publisher::updateSchema($this->pdo);

        $result = $this->pdo->query("SHOW TABLES LIKE '{$basePrefix}_proj_test_published_files'");
        $this->assertSame(1, $result->rowCount());

        $result = $this->pdo->query("SHOW TABLES LIKE '{$basePrefix}_proj_test_published_urls'");
        $this->assertSame(1, $result->rowCount());

        // the publisher must be able to use the tables afterwards
        file_put_contents($this->source . "test.txt", "content");
        $this->publisher->publishFile($this->source . "test.txt", "test.txt");
        $this->assertFileExists($this->target . "test.txt");
    }
    // }}}
}

/* vim:set ft=php sw=4 sts=4 fdm=marker et : */
