<?php

declare(strict_types=1);

namespace App\Core;

use InvalidArgumentException;
use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;
use Throwable;

/**
 * The single PDO gateway for the whole application.
 *
 * Rules enforced here:
 *  - real prepared statements only (emulation off), exceptions on every error;
 *  - utf8mb4 connection, session time zone UTC (display conversion to Asia/Manila
 *    happens in the presentation layer);
 *  - strict SQL mode, so MySQL refuses bad data instead of silently truncating it;
 *  - one transaction() helper that commits or rolls back as a unit.
 */
final class Database
{
    private int $savepoints = 0;

    private static ?Database $instance = null;

    private ?PDO $pdo = null;

    /** @param array<string, mixed> $config */
    public function __construct(private array $config)
    {
    }

    public static function instance(): self
    {
        if (self::$instance === null) {
            $config = Config::get('database');
            if (!is_array($config)) {
                throw new RuntimeException('Database configuration is missing (config/database.php).');
            }
            self::$instance = new self($config);
        }
        return self::$instance;
    }

    /** Replaces the shared instance (used by the test runner). */
    public static function setInstance(?self $db): void
    {
        self::$instance = $db;
    }

    /** The business this connection's @ngc_business_id currently holds (false = not set yet). */
    private int|null|false $appliedBusiness = false;

    public function pdo(): PDO
    {
        if ($this->pdo === null) {
            $this->pdo = $this->connect();
        }
        // MAIN / KMB separation (migration 0012): the business views read
        // @ngc_business_id. Keep it equal to the request's active business.
        $business = Business::id();
        if ($business !== $this->appliedBusiness) {
            $this->pdo->exec($business === null ? 'SET @ngc_business_id = NULL' : 'SET @ngc_business_id = ' . (int) $business);
            $this->appliedBusiness = $business;
        }
        return $this->pdo;
    }

    private function connect(): PDO
    {
        $c = $this->config;
        $charset = $c['charset'] ?? 'utf8mb4';
        $collation = $c['collation'] ?? 'utf8mb4_unicode_ci';

        if (!preg_match('/^[a-z0-9_]+$/i', $charset) || !preg_match('/^[a-z0-9_]+$/i', $collation)) {
            throw new InvalidArgumentException('Invalid database charset or collation.');
        }

        if (!empty($c['socket'])) {
            $dsn = sprintf('mysql:unix_socket=%s;dbname=%s;charset=%s', $c['socket'], $c['database'], $charset);
        } else {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $c['host'] ?? '127.0.0.1',
                (int) ($c['port'] ?? 3306),
                $c['database'] ?? '',
                $charset
            );
        }

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::ATTR_TIMEOUT => (int) ($c['timeout'] ?? 5),
        ];

        try {
            $pdo = new PDO($dsn, (string) ($c['username'] ?? ''), (string) ($c['password'] ?? ''), $options);
        } catch (PDOException $e) {
            // Never leak the DSN or password; keep the driver's error code and reason.
            throw new RuntimeException(
                'Could not connect to the database: ' . self::safeMessage($e),
                (int) $e->getCode(),
                $e
            );
        }

        $pdo->exec("SET NAMES {$charset} COLLATE {$collation}");
        $pdo->exec("SET time_zone = '+00:00'");
        $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,"
            . "ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");

        return $pdo;
    }

    /**
     * Strips anything that could echo credentials back from a PDO error message.
     */
    public static function safeMessage(Throwable $e): string
    {
        $msg = $e->getMessage();
        $msg = preg_replace("/using password: (YES|NO)/i", 'using password: ***', $msg) ?? $msg;
        $msg = preg_replace("/'[^']*'@'[^']*'/", "'***'@'***'", $msg) ?? $msg;
        return $msg;
    }

    /**
     * Prepares and executes a statement. Every value must be passed as a
     * parameter; never interpolate user input into $sql.
     *
     * @param array<int|string, mixed> $params
     */
    public function query(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->pdo()->prepare($sql);
        foreach ($params as $key => $value) {
            $name = is_int($key) ? $key + 1 : (str_starts_with($key, ':') ? $key : ':' . $key);
            $stmt->bindValue($name, $value, self::pdoType($value));
        }
        $stmt->execute();
        return $stmt;
    }

    /** @param array<int|string, mixed> $params @return array<string, mixed>|null */
    public function fetch(string $sql, array $params = []): ?array
    {
        $row = $this->query($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** @param array<int|string, mixed> $params @return list<array<string, mixed>> */
    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->query($sql, $params)->fetchAll();
    }

    /** @param array<int|string, mixed> $params */
    public function fetchValue(string $sql, array $params = []): mixed
    {
        $value = $this->query($sql, $params)->fetchColumn();
        return $value === false ? null : $value;
    }

    /** Runs an INSERT/UPDATE/DELETE and returns the number of affected rows. */
    public function execute(string $sql, array $params = []): int
    {
        return $this->query($sql, $params)->rowCount();
    }

    /**
     * Inserts one row and returns the new auto-increment id.
     *
     * @param array<string, mixed> $data column => value
     */
    public function insert(string $table, array $data): int
    {
        if ($data === []) {
            throw new InvalidArgumentException('Cannot insert an empty row.');
        }
        $columns = array_keys($data);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            self::identifier($table),
            implode(', ', array_map([self::class, 'identifier'], $columns)),
            implode(', ', array_map(static fn ($c) => ':' . $c, $columns))
        );
        $this->query($sql, $data);
        return (int) $this->pdo()->lastInsertId();
    }

    public function lastInsertId(): int
    {
        return (int) $this->pdo()->lastInsertId();
    }

    /**
     * Runs $callback inside one transaction. Commits if it returns normally,
     * rolls back and rethrows if anything throws. A nested call joins the
     * outer transaction instead of opening a second one, so the outermost
     * caller decides the outcome.
     *
     * @template T
     * @param callable(self): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $pdo = $this->pdo();
        if ($pdo->inTransaction()) {
            // Nested: a savepoint, so a failure undoes exactly this unit of work
            // (and the error still reaches the caller).
            $name = 'sp_' . (++$this->savepoints);
            $pdo->exec("SAVEPOINT {$name}");
            try {
                $result = $callback($this);
                $pdo->exec("RELEASE SAVEPOINT {$name}");
                return $result;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->exec("ROLLBACK TO SAVEPOINT {$name}");
                }
                throw $e;
            }
        }

        $pdo->beginTransaction();
        try {
            $result = $callback($this);
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function inTransaction(): bool
    {
        return $this->pdo !== null && $this->pdo->inTransaction();
    }

    /**
     * Quotes a table or column name. Only plain identifiers are accepted, so a
     * name can never carry SQL. Use for names chosen by code, never by users.
     */
    public static function identifier(string $name): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}(\.[A-Za-z_][A-Za-z0-9_]{0,63})?$/', $name)) {
            throw new InvalidArgumentException("Invalid SQL identifier: {$name}");
        }
        return implode('.', array_map(static fn ($p) => '`' . $p . '`', explode('.', $name)));
    }

    private static function pdoType(mixed $value): int
    {
        return match (true) {
            is_int($value) => PDO::PARAM_INT,
            is_bool($value) => PDO::PARAM_BOOL,
            $value === null => PDO::PARAM_NULL,
            default => PDO::PARAM_STR,
        };
    }

    /**
     * Connection details for the health check.
     *
     * @return array<string, mixed>
     */
    public function serverInfo(): array
    {
        $row = $this->fetch(
            'SELECT VERSION() AS version, DATABASE() AS db, @@session.time_zone AS tz, '
            . '@@character_set_connection AS charset, @@collation_connection AS collation, '
            . 'UTC_TIMESTAMP() AS utc_now'
        ) ?? [];

        $engines = $this->fetchAll("SELECT ENGINE, SUPPORT FROM information_schema.ENGINES WHERE ENGINE = 'InnoDB'");
        $row['innodb'] = isset($engines[0]) && in_array($engines[0]['SUPPORT'], ['YES', 'DEFAULT'], true);
        $row['is_mariadb'] = stripos((string) ($row['version'] ?? ''), 'mariadb') !== false;

        return $row;
    }
}
