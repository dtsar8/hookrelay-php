<?php
declare(strict_types=1);

namespace App;

/** Runtime configuration. Every knob is an env var (see .env.example). */
final class Config
{
    /** @param int[] $retrySchedule delays in seconds, indexed by failed attempt number (1-based) */
    public function __construct(
        public readonly string $dsn,
        public readonly ?string $dbUser,
        public readonly ?string $dbPass,
        public readonly string $apiKey = '',
        public readonly int $maxAttempts = 7,
        public readonly int $maxPayloadBytes = 262144,
        public readonly array $retrySchedule = [5, 300, 1800, 7200, 18000, 36000],
        public readonly int $jitterPercent = 20,
        public readonly int $requestTimeoutSec = 10,
        public readonly bool $allowPrivateUrls = false,
        public readonly bool $autoMigrate = true,
        public readonly int $staleClaimSec = 120,
    ) {}

    public static function fromEnv(): self
    {
        $schedule = array_filter(array_map('intval', explode(',', getenv('RETRY_SCHEDULE') ?: '')));
        $databaseUrl = getenv('DATABASE_URL') ?: '';
        [$dsn, $dbUser, $dbPass] = self::dsnFromEnv($databaseUrl);

        return new self(
            dsn: $dsn,
            dbUser: $dbUser,
            dbPass: $dbPass,
            apiKey: (string)(getenv('API_KEY') ?: ''),
            maxAttempts: max(1, (int)(getenv('MAX_ATTEMPTS') ?: 7)),
            maxPayloadBytes: max(1024, (int)(getenv('MAX_PAYLOAD_BYTES') ?: 262144)),
            retrySchedule: $schedule !== [] ? array_values($schedule) : [5, 300, 1800, 7200, 18000, 36000],
            jitterPercent: max(0, min(100, (int)(getenv('JITTER_PERCENT') ?: 20))),
            requestTimeoutSec: max(1, (int)(getenv('REQUEST_TIMEOUT_SEC') ?: 10)),
            allowPrivateUrls: (getenv('ALLOW_PRIVATE_URLS') ?: '') === '1',
            autoMigrate: (getenv('DB_AUTO_MIGRATE') ?: '1') !== '0',
            staleClaimSec: max(10, (int)(getenv('STALE_CLAIM_SEC') ?: 120)),
        );
    }

    /** @return array{0:string,1:?string,2:?string} [dsn, user, password] */
    private static function dsnFromEnv(string $databaseUrl): array
    {
        $user = getenv('DB_USER') ?: null;
        $pass = getenv('DB_PASSWORD') ?: null;
        if ($databaseUrl !== '') {
            $p = parse_url($databaseUrl);
            if ($p !== false && isset($p['host'])) {
                $name = ltrim($p['path'] ?? '', '/');
                $dsn = sprintf(
                    'pgsql:host=%s;port=%d;dbname=%s',
                    $p['host'], $p['port'] ?? 5432, $name !== '' ? $name : 'rusthook',
                );
                return [$dsn, isset($p['user']) ? urldecode($p['user']) : $user, isset($p['pass']) ? urldecode($p['pass']) : $pass];
            }
        }
        $dsn = getenv('DB_DSN') ?: '';
        if ($dsn === '') {
            $file = dirname(__DIR__) . '/data/app.sqlite';
            $dsn = 'sqlite:' . $file;
        }
        if (str_starts_with($dsn, 'sqlite:') && !str_starts_with($dsn, 'sqlite::memory:')) {
            $dir = dirname(substr($dsn, strlen('sqlite:')));
            if ($dir !== '' && !is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
        }
        return [$dsn, $user ?: null, $pass ?: null];
    }
}
