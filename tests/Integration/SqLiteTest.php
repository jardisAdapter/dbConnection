<?php

declare(strict_types=1);

namespace JardisAdapter\DbConnection\Tests\Integration;

use JardisAdapter\DbConnection\Connection\SqLite;
use JardisAdapter\DbConnection\Config\SqliteConfig;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Integration tests for SQLite PDO connection.
 */
final class SqLiteTest extends TestCase
{
    private ?SqLite $connection = null;
    private ?SqLite $otherConnection = null;
    private string $testDbPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testDbPath = sys_get_temp_dir() . '/test_sqlite_' . uniqid() . '.db';
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            $this->connection->disconnect();
            $this->connection = null;
        }

        if ($this->otherConnection !== null) {
            $this->otherConnection->disconnect();
            $this->otherConnection = null;
        }

        if (file_exists($this->testDbPath)) {
            unlink($this->testDbPath);
        }

        parent::tearDown();
    }

    public function testConnectionCanBeEstablished(): void
    {
        $config = new SqliteConfig(path: $this->testDbPath);
        $this->connection = new SqLite($config);

        // Bescheid Rolf 2026-10-15: alle Dienste lazy - Konstruktion oeffnet nichts, pdo()/connect() oeffnet.
        $this->assertFalse($this->connection->isConnected());
        $this->connection->connect();
        $this->assertTrue($this->connection->isConnected());
        $this->assertSame('sqlite', $this->connection->getDriverName());
    }

    public function testInMemoryDatabaseWorks(): void
    {
        $config = new SqliteConfig(path: ':memory:');
        $this->connection = new SqLite($config);

        // Bescheid Rolf 2026-10-15: alle Dienste lazy - Konstruktion oeffnet nichts, pdo()/connect() oeffnet.
        $this->assertFalse($this->connection->isConnected());
        $this->connection->connect();
        $this->assertTrue($this->connection->isConnected());
        $this->assertSame('sqlite', $this->connection->getDriverName());
    }

    public function testPdoReturnsValidPdoInstance(): void
    {
        $config = new SqliteConfig(path: $this->testDbPath);
        $this->connection = new SqLite($config);
        $pdo = $this->connection->pdo();

        $this->assertInstanceOf(\PDO::class, $pdo);
        $this->assertSame('sqlite', $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
    }

    public function testDisconnectClearsConnection(): void
    {
        $config = new SqliteConfig(path: $this->testDbPath);
        $this->connection = new SqLite($config);
        // Bescheid Rolf 2026-10-15: alle Dienste lazy - Konstruktion oeffnet nichts, pdo()/connect() oeffnet.
        $this->connection->connect();
        $this->assertTrue($this->connection->isConnected());

        $this->connection->disconnect();

        $this->assertFalse($this->connection->isConnected());
    }

    public function testReconnectRestoresConnection(): void
    {
        $config = new SqliteConfig(path: $this->testDbPath);
        $this->connection = new SqLite($config);
        $this->connection->disconnect();
        $this->assertFalse($this->connection->isConnected());

        $this->connection->reconnect();

        $this->assertTrue($this->connection->isConnected());
    }

    public function testGetDatabaseName(): void
    {
        $config = new SqliteConfig(path: $this->testDbPath);
        $this->connection = new SqLite($config);
        $database = $this->connection->getDatabaseName();

        $this->assertSame(basename($this->testDbPath), $database);
    }

    public function testGetDatabasePath(): void
    {
        $config = new SqliteConfig(path: $this->testDbPath);
        $this->connection = new SqLite($config);
        $path = $this->connection->getDatabasePath();

        $this->assertSame($this->testDbPath, $path);
    }

    public function testGetServerVersion(): void
    {
        $config = new SqliteConfig(path: $this->testDbPath);
        $this->connection = new SqLite($config);
        $version = $this->connection->getServerVersion();

        $this->assertNotEmpty($version);
        $this->assertMatchesRegularExpression('/^\d+\.\d+/', $version);
    }

    public function testTransactionBeginCommit(): void
    {
        $config = new SqliteConfig(path: $this->testDbPath);
        $this->connection = new SqLite($config);
        $pdo = $this->connection->pdo();

        $pdo->exec('CREATE TABLE IF NOT EXISTS test_table (id INTEGER PRIMARY KEY AUTOINCREMENT, value TEXT)');

        $this->connection->beginTransaction();
        $this->assertTrue($this->connection->inTransaction());

        $pdo->exec("INSERT INTO test_table (value) VALUES ('test')");

        $this->connection->commit();
        $this->assertFalse($this->connection->inTransaction());

        $stmt = $pdo->query('SELECT COUNT(*) FROM test_table');
        $count = $stmt->fetchColumn();
        $this->assertGreaterThanOrEqual(1, $count);
    }

    public function testTransactionRollback(): void
    {
        $config = new SqliteConfig(path: $this->testDbPath);
        $this->connection = new SqLite($config);
        $pdo = $this->connection->pdo();

        $pdo->exec('CREATE TABLE IF NOT EXISTS test_table (id INTEGER PRIMARY KEY AUTOINCREMENT, value TEXT)');
        $pdo->exec('DELETE FROM test_table');

        $this->connection->beginTransaction();
        $pdo->exec("INSERT INTO test_table (value) VALUES ('test')");

        $this->connection->rollback();
        $this->assertFalse($this->connection->inTransaction());

        $stmt = $pdo->query('SELECT COUNT(*) FROM test_table');
        $count = $stmt->fetchColumn();
        $this->assertSame(0, $count);
    }

    public function testTransactionHoldsWriteLockAgainstOtherConnectionAndStillLetsItRead(): void
    {
        $writer = $this->openFileConnectionWithTable();
        $other = $this->openOtherConnection();
        $writer->beginTransaction();

        $writeBlocked = null;
        try {
            $other->pdo()->exec("INSERT INTO test_table (value) VALUES ('other')");
        } catch (\PDOException $e) {
            $writeBlocked = $e;
        }
        $rowsWhileOpen = (int) $other->pdo()->query('SELECT COUNT(*) FROM test_table')->fetchColumn();
        $writer->commit();
        $other->pdo()->exec("INSERT INTO test_table (value) VALUES ('other')");
        $rowsAfterCommit = (int) $other->pdo()->query('SELECT COUNT(*) FROM test_table')->fetchColumn();

        $this->assertInstanceOf(\PDOException::class, $writeBlocked);
        $this->assertSame(0, $rowsWhileOpen);
        $this->assertSame(1, $rowsAfterCommit);
    }

    public function testTransactionStateIsConsistentOnConnectionAndPdoAndDataFollowsOutcome(): void
    {
        $connection = $this->openFileConnectionWithTable();
        $pdo = $connection->pdo();

        $connection->beginTransaction();
        $stateAfterBegin = [$connection->inTransaction(), $pdo->inTransaction()];
        $pdo->exec("INSERT INTO test_table (value) VALUES ('kept')");
        $connection->commit();
        $stateAfterCommit = [$connection->inTransaction(), $pdo->inTransaction()];

        $connection->beginTransaction();
        $pdo->exec("INSERT INTO test_table (value) VALUES ('discarded')");
        $connection->rollback();
        $stateAfterRollback = [$connection->inTransaction(), $pdo->inTransaction()];
        $values = $pdo->query('SELECT value FROM test_table')->fetchAll(\PDO::FETCH_COLUMN);

        $this->assertSame([true, true], $stateAfterBegin);
        $this->assertSame([false, false], $stateAfterCommit);
        $this->assertSame([false, false], $stateAfterRollback);
        $this->assertSame(['kept'], $values);
    }

    public function testSavepointsWorkInsideTransaction(): void
    {
        $connection = $this->openFileConnectionWithTable();
        $pdo = $connection->pdo();

        $connection->beginTransaction();
        $pdo->exec("INSERT INTO test_table (value) VALUES ('outer')");
        $connection->savepoint('step_one');
        $pdo->exec("INSERT INTO test_table (value) VALUES ('discarded')");
        $connection->rollbackToSavepoint('step_one');
        $connection->releaseSavepoint('step_one');
        $connection->savepoint('step_two');
        $pdo->exec("INSERT INTO test_table (value) VALUES ('nested')");
        $connection->releaseSavepoint('step_two');
        $connection->commit();

        $values = $pdo->query('SELECT value FROM test_table ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['outer', 'nested'], $values);
    }

    public function testBeginFailsWhenWriteLockIsHeldElsewhereAndConnectionStaysUsable(): void
    {
        $holder = $this->openFileConnectionWithTable();
        $waiter = $this->openOtherConnection();
        $holder->beginTransaction();

        $failure = null;
        try {
            $waiter->beginTransaction();
        } catch (RuntimeException $e) {
            $failure = $e;
        }
        $waiterInTransaction = $waiter->inTransaction();
        $holder->commit();
        $waiter->beginTransaction();
        $waiter->pdo()->exec("INSERT INTO test_table (value) VALUES ('after')");
        $waiter->commit();

        $this->assertInstanceOf(RuntimeException::class, $failure);
        $this->assertStringContainsString('Failed to begin transaction', $failure->getMessage());
        $this->assertFalse($waiterInTransaction);
        $this->assertSame(1, (int) $holder->pdo()->query('SELECT COUNT(*) FROM test_table')->fetchColumn());
    }

    public function testSecondBeginOnSameConnectionThrowsAndKeepsFirstTransactionOpen(): void
    {
        $connection = $this->openFileConnectionWithTable();
        $pdo = $connection->pdo();
        $connection->beginTransaction();
        $pdo->exec("INSERT INTO test_table (value) VALUES ('first')");

        $failure = null;
        try {
            $connection->beginTransaction();
        } catch (RuntimeException $e) {
            $failure = $e;
        }
        $stillOpen = $connection->inTransaction();
        $connection->commit();

        $this->assertInstanceOf(RuntimeException::class, $failure);
        $this->assertStringContainsString('Failed to begin transaction', $failure->getMessage());
        $this->assertTrue($stillOpen);
        $this->assertSame(['first'], $pdo->query('SELECT value FROM test_table')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testTransactionWorksOnInMemoryDatabase(): void
    {
        $this->connection = new SqLite(new SqliteConfig(path: ':memory:'));
        $pdo = $this->connection->pdo();
        $pdo->exec('CREATE TABLE test_table (id INTEGER PRIMARY KEY AUTOINCREMENT, value TEXT)');

        $this->connection->beginTransaction();
        $pdo->exec("INSERT INTO test_table (value) VALUES ('memory')");
        $this->connection->commit();

        $this->assertFalse($this->connection->inTransaction());
        $this->assertSame(['memory'], $pdo->query('SELECT value FROM test_table')->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function openFileConnectionWithTable(): SqLite
    {
        $this->connection = new SqLite(new SqliteConfig(path: $this->testDbPath));
        $this->connection->pdo()->exec(
            'CREATE TABLE test_table (id INTEGER PRIMARY KEY AUTOINCREMENT, value TEXT)'
        );

        return $this->connection;
    }

    /** Second connection to the same file that does not wait for locks. */
    private function openOtherConnection(): SqLite
    {
        $this->otherConnection = new SqLite(new SqliteConfig(path: $this->testDbPath));
        $this->otherConnection->pdo()->exec('PRAGMA busy_timeout = 0');

        return $this->otherConnection;
    }

    public function testPdoThrowsExceptionWhenNotConnected(): void
    {
        $config = new SqliteConfig(path: $this->testDbPath);
        $this->connection = new SqLite($config);
        $this->connection->disconnect();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No active database connection');

        $this->connection->pdo();
    }

    public function testInvalidPathThrowsException(): void
    {
        $invalidPath = '/non/existent/path/database.db';
        $config = new SqliteConfig(path: $invalidPath);

        // Bescheid Rolf 2026-10-15: alle Dienste lazy - der Pfadfehler erscheint erst beim ersten Zugriff.
        $this->connection = new SqLite($config);
        $this->assertFalse($this->connection->isConnected());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SQLite database directory is not writable');

        $this->connection->pdo();
    }

    public function testCustomPdoOptions(): void
    {
        $customOptions = [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ];

        $config = new SqliteConfig(
            path: $this->testDbPath,
            options: $customOptions
        );

        $this->connection = new SqLite($config);
        $pdo = $this->connection->pdo();
        $errorMode = $pdo->getAttribute(\PDO::ATTR_ERRMODE);

        $this->assertSame(\PDO::ERRMODE_EXCEPTION, $errorMode);
    }

    public function testForeignKeysAreEnabled(): void
    {
        $config = new SqliteConfig(path: $this->testDbPath);
        $this->connection = new SqLite($config);
        $pdo = $this->connection->pdo();

        $stmt = $pdo->query('PRAGMA foreign_keys');
        $result = $stmt->fetchColumn();

        $this->assertSame(1, $result);
    }

    public function testWalModeIsEnabled(): void
    {
        $config = new SqliteConfig(path: $this->testDbPath);
        $this->connection = new SqLite($config);
        $pdo = $this->connection->pdo();

        $stmt = $pdo->query('PRAGMA journal_mode');
        $result = $stmt->fetchColumn();

        $this->assertSame('wal', strtolower($result));
    }

    public function testVacuumExecutes(): void
    {
        $config = new SqliteConfig(path: $this->testDbPath);
        $this->connection = new SqLite($config);
        $pdo = $this->connection->pdo();

        $pdo->exec('CREATE TABLE test_table (id INTEGER PRIMARY KEY, value TEXT)');
        $pdo->exec("INSERT INTO test_table (value) VALUES ('test')");
        $pdo->exec('DELETE FROM test_table');

        $this->connection->vacuum();

        $this->assertTrue(true);
    }

    public function testReconnectWithOptimizations(): void
    {
        $config = new SqliteConfig(path: $this->testDbPath);
        $this->connection = new SqLite($config);
        $this->connection->disconnect();

        $this->connection->reconnect();

        $pdo = $this->connection->pdo();
        $stmt = $pdo->query('PRAGMA foreign_keys');
        $result = $stmt->fetchColumn();

        $this->assertSame(1, $result);
        $this->assertTrue($this->connection->isConnected());
    }

    public function testValidateDatabasePathWithNonWritableDirectory(): void
    {
        $invalidPath = '/root/readonly/database.db';
        $config = new SqliteConfig(path: $invalidPath);

        // Bescheid Rolf 2026-10-15: alle Dienste lazy - der Pfadfehler erscheint erst beim ersten Zugriff.
        $this->connection = new SqLite($config);
        $this->assertFalse($this->connection->isConnected());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SQLite database directory is not writable');

        $this->connection->pdo();
    }

    public function testValidateDatabasePathWithNonReadableFile(): void
    {
        $readOnlyPath = sys_get_temp_dir() . '/readonly_' . uniqid() . '.db';
        touch($readOnlyPath);
        chmod($readOnlyPath, 0000);

        $config = new SqliteConfig(path: $readOnlyPath);

        try {
            // Bescheid Rolf 2026-10-15: alle Dienste lazy - die Pfadpruefung greift beim ersten Zugriff.
            $this->connection = new SqLite($config);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('SQLite database file is not readable');

            $this->connection->pdo();
        } finally {
            chmod($readOnlyPath, 0644);
            if (file_exists($readOnlyPath)) {
                unlink($readOnlyPath);
            }
        }
    }

    public function testReconnectRestoresOptimizations(): void
    {
        $config = new SqliteConfig(path: $this->testDbPath);
        $this->connection = new SqLite($config);
        $this->connection->disconnect();

        $this->connection->reconnect();

        $pdo = $this->connection->pdo();

        $stmt = $pdo->query('PRAGMA foreign_keys');
        $result = $stmt->fetchColumn();
        $this->assertSame(1, $result);

        $stmt = $pdo->query('PRAGMA journal_mode');
        $result = $stmt->fetchColumn();
        $this->assertSame('wal', strtolower($result));
    }

    public function testReconnectAfterManualDisconnect(): void
    {
        $config = new SqliteConfig(path: $this->testDbPath);
        $this->connection = new SqLite($config);

        $this->connection->disconnect();
        $this->assertFalse($this->connection->isConnected());

        $this->connection->reconnect();
        $this->assertTrue($this->connection->isConnected());

        $pdo = $this->connection->pdo();
        $result = $pdo->query('SELECT 1')->fetch();
        $this->assertNotFalse($result);
    }

    public function testVacuumOnLargerDatabase(): void
    {
        $config = new SqliteConfig(path: $this->testDbPath);
        $this->connection = new SqLite($config);
        $pdo = $this->connection->pdo();

        $pdo->exec('CREATE TABLE large_table (id INTEGER PRIMARY KEY, data TEXT)');
        for ($i = 0; $i < 100; $i++) {
            $pdo->exec("INSERT INTO large_table (data) VALUES ('data_$i')");
        }

        $pdo->exec('DELETE FROM large_table WHERE id % 2 = 0');

        $sizeBefore = filesize($this->testDbPath);

        $this->connection->vacuum();

        $sizeAfter = filesize($this->testDbPath);

        $this->assertGreaterThan(0, $sizeBefore);
        $this->assertGreaterThan(0, $sizeAfter);
    }

    public function testConnectionWithCustomOptions(): void
    {
        $customOptions = [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ];

        $config = new SqliteConfig(
            path: $this->testDbPath,
            options: $customOptions
        );

        $this->connection = new SqLite($config);
        $pdo = $this->connection->pdo();

        $this->assertSame(\PDO::ERRMODE_EXCEPTION, $pdo->getAttribute(\PDO::ATTR_ERRMODE));
    }

    public function testReconnectFailureWithInvalidPath(): void
    {
        $config = new SqliteConfig(path: $this->testDbPath);
        $this->connection = new SqLite($config);
        // Bescheid Rolf 2026-10-15: alle Dienste lazy - Ausgangslage "war verbunden" jetzt explizit herstellen.
        $this->connection->connect();

        $this->connection->disconnect();

        unlink($this->testDbPath);
        $invalidDir = dirname($this->testDbPath) . '/nonexistent';
        $reflection = new \ReflectionClass($this->connection);
        $configProperty = $reflection->getProperty('config');
        $configProperty->setAccessible(true);
        $configProperty->setValue($this->connection, new SqliteConfig(path: $invalidDir . '/test.db'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not connect to sqlite database');

        $this->connection->reconnect();
    }
}
