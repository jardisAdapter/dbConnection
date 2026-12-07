---
name: adapter-dbconnection
description: PDO connection pool, read/write splitting, MySQL/Postgres/SQLite. Use for database connections or jardisadapter/dbconnection.
user-invocable: false
zone: post-active
persona: C
prerequisites: [foundation-architecture, foundation-patterns]
next: [support-dbquery, support-repository]
---

# DBCONNECTION_COMPONENT_SKILL
> jardisadapter/dbconnection | NS: `JardisAdapter\DbConnection` | PDO connection management | PHP 8.2+

## ARCHITECTURE
```
ConnectionFactory → DbConnectionInterface (mysql/postgres/sqlite/fromPdo)
ConnectionPool    → writer + readers[], health checks, load balancing, failover
```
Connections always injected — never created internally by consumers.

**Lazy:** `mysql()`/`postgres()`/`sqlite()` open no socket and no file. The connection opens on first access (`pdo()`, a query, a transaction); a request without DB access opens no connection. A connection error is thrown there (same `RuntimeException`), not at creation. `isConnected()` is `false` until the first access; `connect()` connects eagerly; an explicit `disconnect()` is not reopened implicitly. SQLite validates the path and applies its PRAGMAs (foreign_keys, WAL, …) at the first open and after every `reconnect()` (a failing PRAGMA, e.g. a file that is not a database, is a `RuntimeException('Could not apply SQLite PRAGMAs: …', previous: PDOException)` and leaves the connection closed); for `:memory:` `reconnect()` keeps an open handle (a new handle would be an empty database), only an explicit `disconnect()` followed by `reconnect()` yields a fresh one. A failed pool health check names its cause: `RuntimeException('Writer connection health check failed: <cause>', previous: $e)` (same for readers).

**SQLite transactions:** `SqLite::beginTransaction()` takes the write lock at the start (`BEGIN IMMEDIATE`). Writers queue up for the busy timeout (PDO default 60 s) instead of being refused with `database is locked` at the first write; readers keep reading in WAL mode; a transaction that only reads holds the write lock too. `PDO::inTransaction()`/`commit()`/`rollBack()` stay accurate on the raw handle. If the lock is not obtained: `RuntimeException('Failed to begin transaction: …')`, the connection is not in a transaction.

## FACTORY SIGNATURES
```php
$factory = new ConnectionFactory();
$factory->mysql(string $host, string $user, string $password, string $database, int $port = 3306, string $charset = 'utf8mb4', array $options = []);
$factory->postgres(string $host, string $user, string $password, string $database, int $port = 5432, array $options = []);
$factory->sqlite(string $path = ':memory:', array $options = []);
$factory->fromPdo(PDO $pdo, bool $manageLifecycle = false);
```

## CONNECTION METHODS
```php
$conn->pdo();              // PDO instance
$conn->isConnected();      // bool
$conn->connect();          // eager connect (optional — pdo() connects lazily)
$conn->disconnect();
$conn->reconnect();
$conn->getDatabaseName();  // string
$conn->getServerVersion(); // e.g. "8.0.32"
$conn->getDriverName();    // 'mysql'|'pgsql'|'sqlite'
$conn->inTransaction();    // bool
$conn->beginTransaction();
$conn->commit();
$conn->rollback();
// Nested brackets (JardisSupport\Contract\DbConnection\SavepointInterface — implemented by every connection here)
$conn->savepoint('name');           // SAVEPOINT name
$conn->releaseSavepoint('name');    // RELEASE SAVEPOINT name — keeps the nested work
$conn->rollbackToSavepoint('name'); // ROLLBACK TO SAVEPOINT name — discards only the nested work
// name = [A-Za-z_][A-Za-z0-9_]*, max 63 chars (InvalidArgumentException); no active transaction → RuntimeException
```
Pool: `getWriter()` returns `DbConnectionInterface` — check `instanceof SavepointInterface` before calling.

## EXTERNAL CONNECTIONS (fromPdo)
Wraps existing PDO from frameworks or legacy systems.

| Behavior | Native drivers | `fromPdo` (manageLifecycle: false) |
|----------|---------------|-------------------------------------|
| `connect()` | idempotent reconnect | throws `RuntimeException` if disconnected |
| `disconnect()` | closes PDO | no-op |
| `reconnect()` | rebuilds via DSN | if connected: `SELECT 1` health check; if disconnected: throws `RuntimeException` |
| `isConnected()` after disconnect | `false` | `true` |
| `getDatabaseName()` | from config | auto-detected from PDO |

- `manageLifecycle: true` → `disconnect()` closes PDO, `isConnected()` → `false`
- **Pool caveat:** External connections cannot auto-recover; pool skips dead connection but cannot replace it

## CONNECTION POOL
```php
use JardisAdapter\DbConnection\{ConnectionPool};
use JardisAdapter\DbConnection\Config\ConnectionPoolConfig;

$pool = new ConnectionPool(
    writer: $factory->mysql('primary', 'user', 'pass', 'mydb'),
    readers: [
        $factory->mysql('replica1', 'user', 'pass', 'mydb'),
        $factory->mysql('replica2', 'user', 'pass', 'mydb'),
    ],
    config: new ConnectionPoolConfig(
        loadBalancingStrategy: ConnectionPoolConfig::STRATEGY_ROUND_ROBIN,
        validateConnections: true,
        healthCheckCacheTtl: 30,
        healthCheckNegativeCacheTtl: 0,
    )
);

// Without replication (writer used for reads)
$pool = new ConnectionPool(writer: $factory->mysql('localhost', 'user', 'pass', 'mydb'));

$pool->getWriter();       // INSERT/UPDATE/DELETE
$pool->getReader();       // SELECT (load-balanced)
$pool->getReaders();      // all reader connections
$pool->getReaderCount();  // int
$pool->getStats();        // ['reads', 'writes', 'failovers', 'readers']
$pool->resetStats();
```

Load balancing strategies: `STRATEGY_ROUND_ROBIN` (default), `STRATEGY_RANDOM`.

**Transaction-sticky reads:** `ConnectionPoolConfig::$stickyWriterDuringTransaction` (default
`true`) makes `getReader()` return the writer while `$writer->inTransaction()` is true — same
health check as `getWriter()`, throws the same `RuntimeException` if unhealthy. Pass
`stickyWriterDuringTransaction: false` (kernel: `DB_POOL_STICKY_WRITER=false`) to keep reader
routing during a transaction; a pool without config uses the default. `getReaders()`/
`getReaderCount()` still report the configured reader topology, not the per-call routing decision.
Limit: consumers that cache a connection once per instance must fetch it inside the transaction.
Kernel bootstrap: without `DB_POOL_STICKY_WRITER` the package default applies; a set value is
passed through.

## INTERFACES (JardisSupport\Contract\DbConnection)
| Interface | Key methods |
|-----------|-------------|
| `ConnectionInterface` | `connect()`, `disconnect()`, `isConnected()` |
| `DbConnectionInterface extends ConnectionInterface` | `pdo()`, `reconnect()`, transactions, metadata |
| `DatabaseConfigInterface` | `getDsn()`, `getUser()`, `getPassword()`, `getOptions()`, `getDatabaseName()`, `getDriverName()` |
| `ConnectionPoolInterface` | `getReader/getWriter/getReaders/getReaderCount/getStats/resetStats` |

## EXCEPTIONS
- `RuntimeException` — connection errors, external reconnect failures
- `InvalidArgumentException` — configuration errors

## LAYER
- **Infrastructure:** create connections via `ConnectionFactory`
- **Application:** inject `DbConnectionInterface` or `ConnectionPoolInterface`
- **Domain:** NEVER imports connection classes
