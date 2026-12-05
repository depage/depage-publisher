<?php

namespace Depage\Publisher\Tests;

/**
 * In-memory stand-in for the published-files table.
 *
 * The publisher addresses its state table as <prefix>_published_files and
 * asks the database whether a file needs an update before writing it. Tests
 * that only publish files therefore need a pdo that answers those questions
 * without a database server.
 *
 * The stub recognises the statements the publisher issues and keeps the rows
 * in memory, so the "is this file new" and "has the hash changed" decisions
 * behave like they would against mysql.
 */
class StubPublishedFiles
{
    /**
     * published rows, keyed by filenamehash
     *
     * @var array<string, array{filename: string, hash: string, exist: int}>
     */
    protected array $rows = [];

    /**
     * @brief reset
     *
     * drops every row, as a fresh project would have none
     *
     * @return void
     **/
    public function reset(): void
    {
        $this->rows = [];
    }

    /**
     * @brief find
     *
     * @param string $filename
     * @return array|null the published row, or null when the file is new
     **/
    public function find(string $filename): ?array
    {
        return $this->rows[sha1($filename)] ?? null;
    }

    /**
     * @brief remove
     *
     * @param string $filename
     * @return void
     **/
    public function remove(string $filename): void
    {
        unset($this->rows[sha1($filename)]);
    }

    /**
     * @brief store
     *
     * @param string $filename
     * @param string $hash
     * @return void
     **/
    public function store(string $filename, string $hash): void
    {
        $this->rows[sha1($filename)] = [
            'filename' => $filename,
            'hash' => $hash,
            'exist' => 1,
        ];
    }

    /**
     * @brief setExist
     *
     * @param string $filename
     * @param int $exist
     * @return void
     **/
    public function setExist(string $filename, int $exist): void
    {
        $key = sha1($filename);

        if (isset($this->rows[$key])) {
            $this->rows[$key]['exist'] = $exist;
        }
    }

    /**
     * @brief setAllExist
     *
     * @param int $exist
     * @return void
     **/
    public function setAllExist(int $exist): void
    {
        foreach ($this->rows as $key => $row) {
            $this->rows[$key]['exist'] = $exist;
        }
    }

    /**
     * @brief all
     *
     * @return array the remaining rows
     **/
    public function all(): array
    {
        return $this->rows;
    }
}

/**
 * Statement stub for the in-memory published-files table.
 *
 * Only the calls the publisher makes are implemented: prepare(), execute(),
 * fetchObject() and fetchColumn().
 */
class StubStatement
{
    /**
     * @brief StubPublishedFiles
     */
    protected StubPublishedFiles $store;

    /**
     * @brief rows left to fetch
     *
     * @var array<int, array{filename: string, hash: string, lastmod: string, exist: int}>
     */
    protected array $result = [];

    /**
     * @brief cursor into $result
     */
    protected int $position = 0;

    /**
     * @brief affectedRowCount
     */
    protected int $rowCount = 0;

    // {{{ __construct()
    /**
     * @brief __construct
     *
     * @param StubPublishedFiles $store
     **/
    public function __construct(StubPublishedFiles $store)
    {
        $this->store = $store;
    }
    // }}}
    // {{{ execute()
    /**
     * @brief execute
     *
     * applies the statement to the in-memory table
     *
     * @param array $parameters named parameters of the statement
     * @return bool
     **/
    public function execute(array $parameters = []): bool
    {
        $this->result = [];
        $this->position = 0;
        $this->rowCount = 0;

        $filename = $parameters['filename'] ?? $parameters['filename1'] ?? $parameters['filename2'] ?? null;
        $hash = $parameters['hash'] ?? null;

        // SELECT hash FROM ... WHERE filenamehash = SHA1(:filename) ...
        if ($filename !== null && $hash === null && isset($parameters['publishId'])) {
            $row = $this->store->find($filename);

            if ($row !== null) {
                $this->result[] = [
                    'filename' => $row['filename'],
                    'hash' => $row['hash'],
                    'lastmod' => date('Y-m-d H:i:s'),
                    'exist' => $row['exist'],
                ];
            }

            return true;
        }

        // DELETE FROM ... WHERE filenamehash = SHA1(:filename) ...
        if ($filename !== null && $hash === null) {
            $this->store->remove($filename);
            $this->rowCount = 1;

            return true;
        }

        // INSERT ... SET publishId, filename, filenamehash, hash, exist
        if ($filename !== null && $hash !== null) {
            $this->store->store($filename, $hash);
            $this->rowCount = 1;

            return true;
        }

        // UPDATE ... SET exist = 1 WHERE filenamehash = SHA1(:filename) ...
        if ($filename !== null && isset($parameters['exist'])) {
            $this->store->setExist($filename, (int) $parameters['exist']);
            $this->rowCount = 1;

            return true;
        }

        // UPDATE ... SET exist=0 WHERE publishId = :publishId
        if (!isset($parameters['filename']) && isset($parameters['publishId']) && isset($parameters['exist'])) {
            $this->store->setAllExist((int) $parameters['exist']);
            $this->rowCount = count($this->store->all());

            return true;
        }

        // SELECT filename FROM ... WHERE publishId = :publishId
        if (isset($parameters['publishId']) && $hash === null) {
            foreach ($this->store->all() as $row) {
                $this->result[] = [
                    'filename' => $row['filename'],
                    'hash' => $row['hash'],
                    'lastmod' => date('Y-m-d H:i:s'),
                    'exist' => $row['exist'],
                ];
            }

            return true;
        }

        return true;
    }
    // }}}
    // {{{ fetchObject()
    /**
     * @brief fetchObject
     *
     * @param string|null $class
     * @param array $constructorArgs
     * @return object|false
     **/
    public function fetchObject(?string $class = null, array $constructorArgs = []): object|false
    {
        $row = $this->result[$this->position++] ?? false;

        if ($row === false) {
            return false;
        }

        return (object) $row;
    }
    // }}}
    // {{{ fetchColumn()
    /**
     * @brief fetchColumn
     *
     * @param int $column
     * @return mixed
     **/
    public function fetchColumn(int $column = 0): mixed
    {
        $row = $this->result[$this->position++] ?? null;

        if ($row === null) {
            return false;
        }

        return array_values($row)[$column] ?? null;
    }
    // }}}
    // {{{ rowCount()
    /**
     * @brief rowCount
     *
     * @return int
     **/
    public function rowCount(): int
    {
        return $this->rowCount;
    }
    // }}}
    // {{{ closeCursor()
    /**
     * @brief closeCursor
     *
     * @return bool
     **/
    public function closeCursor(): bool
    {
        $this->position = 0;

        return true;
    }
    // }}}
}

/**
 * A Depage\Db\Pdo that never connects.
 *
 * Depage\Db\Pdo builds its real connection lazily on the first method call,
 * so an instance created without a constructor throws as soon as the
 * publisher asks it a question. This subclass overrides the lazy
 * initialisation and answers the statements from memory instead.
 */
class StubPdo extends \Depage\Db\Pdo
{
    /**
     * @brief store
     */
    public StubPublishedFiles $store;

    // {{{ __construct()
    /**
     * @brief __construct
     *
     * @param string $prefix table prefix the publisher will use
     **/
    public function __construct(string $prefix = 'publisher_test')
    {
        $this->store = new StubPublishedFiles();

        // the real constructor would open a connection, so the properties
        // are set directly and the pdo property stays null
        $this->prefix = $prefix;
    }
    // }}}
    // {{{ prepare()
    /**
     * @brief prepare
     *
     * @param string $query
     * @param array $options
     * @return StubStatement
     **/
    public function prepare(string $query, array $options = []): StubStatement
    {
        return new StubStatement($this->store);
    }
    // }}}
    // {{{ query()
    /**
     * @brief query
     *
     * @param string $query
     * @return StubStatement
     **/
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): StubStatement
    {
        return new StubStatement($this->store);
    }
    // }}}
    // {{{ exec()
    /**
     * @brief exec
     *
     * @param string $statement
     * @return int
     **/
    public function exec(string $statement): int
    {
        return 0;
    }
    // }}}
    // {{{ lastInsertId()
    /**
     * @brief lastInsertId
     *
     * @param string|null $name
     * @return string
     **/
    public function lastInsertId(?string $name = null): string|false
    {
        return '1';
    }
    // }}}
}
