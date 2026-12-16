<?php
declare(strict_types=1);

namespace App;

use PDO;
use PDOException;
use RuntimeException;

/** PDO wrapper (Postgres in production, SQLite for local dev/tests). */
final class Database
{
    private ?PDO $pdo = null;

    public function __construct(private readonly Config $config) {}

    public function pdo(): PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }
        try {
            $this->pdo = new PDO($this->config->dsn, $this->config->dbUser, $this->config->dbPass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (PDOException $e) {
            throw new RuntimeException(
                'Cannot connect to database using DSN "' . $this->config->dsn . '": ' . $e->getMessage()
                . ' (install pdo_pgsql or pdo_sqlite)',
                0,
                $e,
            );
        }
        if ($this->driver() === 'sqlite') {
            $this->pdo->exec('PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON; PRAGMA busy_timeout=5000');
        }
        return $this->pdo;
    }

    public function driver(): string
    {
        return (string)$this->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    /** Apply the driver migration file from migrations/ (idempotent IF NOT EXISTS). */
    public function migrate(): void
    {
        $file = dirname(__DIR__) . '/migrations/001_' . ($this->driver() === 'pgsql' ? 'postgres' : 'sqlite') . '.sql';
        $sql = file_get_contents($file);
        if ($sql === false) {
            throw new RuntimeException("Migration file not found: {$file}");
        }
        foreach (self::splitStatements($sql) as $statement) {
            $this->pdo()->exec($statement);
        }
    }

    /** @return string[] statements without trailing semicolons (migration SQL has no ';' inside literals) */
    public static function splitStatements(string $sql): array
    {
        // Strip comments first: a ';' inside a comment must not split a statement.
        $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
        $out = [];
        foreach (explode(';', $sql) as $part) {
            $part = trim($part);
            if ($part !== '') {
                $out[] = $part;
            }
        }
        return $out;
    }

    public static function now(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }

    public static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
