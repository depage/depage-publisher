depage-publisher
================

depage-publisher tracks the published state of files and urls in a
database and copies files from the source to the publish target
(local, sftp, ...), so that a publish step only has to copy files
whose content changed.

It is used by depage-cms to publish pages, the file library and the
newsletter, and can be used standalone for any project that needs a
publish step with change detection.

Installation
------------

```bash
composer require depage/publisher
```

Requirements
------------

- PHP >= 8.3
- [depage/db](https://github.com/depage/depage-db)
- [depage/fs](https://github.com/depage/depage-fs)
- a MySQL/MariaDB server

Usage
-----

```php
use Depage\Publisher\Publisher;
use Depage\Fs\Fs;

// the publisher addresses its tables as <prefix>_published_files and
// <prefix>_published_urls, where the prefix ends in _proj_<project>
$pdo = new \Depage\Db\Pdo($dsn, $user, $password, ['prefix' => 'dp_proj_myproject']);
$fs = Fs::factory(""); // the publish target

$publisher = new Publisher($pdo, $fs, $publishId);

// create/update the tables; the pdo must be the project connection whose
// prefix ends in "_proj_<project name>", because the table names in the
// schema files use the "_proj_PROJECTNAME_" placeholder
Publisher::updateSchema($pdo);

$publisher->publishString("content", "test.txt", $updated);
$publisher->publishFile($source, "target.txt", $updated);
```

The database schema lives in `Sql/` and is applied with
`Depage\Db\Schema`; the table names use the `_proj_PROJECTNAME_`
placeholder, which `updateSchema()` replaces with the prefix of the
given pdo.

Tests
-----

The test suite lives in `Tests/` and uses PHPUnit 12.5. The filesystem
tests run everywhere, the tests that track the published state in a
database skip themselves when no database is reachable. See
`Tests/PhpUnit.xml` for the database configuration and the environment
variable overrides.

License (dual)
--------------

- GPL2: http://www.gnu.org/licenses/gpl-2.0.html
- MIT: http://www.opensource.org/licenses/mit-license.php
