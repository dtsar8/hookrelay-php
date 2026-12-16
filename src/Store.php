<?php
declare(strict_types=1);

namespace App;

use PDO;
use PDOException;

/**
 * All persistence. Attempts are append-only: every try is a row.
 * Delivery state machine: pending -> in_flight -> delivered
 *                                       \-> failed -> (new row) retry_scheduled -> ...
 *                                       \-> failed -> dlq (terminal, no new row)
 * Concurrent workers claim rows with FOR UPDATE SKIP LOCKED on Postgres
 * (BEGIN IMMEDIATE + the same UPDATE on SQLite, which has no SKIP LOCKED).
 */
final class Store
{
    public function __construct(private readonly Database $db) {}

    private function pdo(): PDO
    {
        return $this->db->pdo();
    }

    // ---------- Endpoints ----------

    public function createEndpoint(string $url, string $secret, ?array $eventTypes, ?int $rateLimit): array
    {
        $now = Database::now();
        $row = [
            'id' => Database::uuid(),
            'url' => $url,
            'secret' => $secret,
            'event_types' => $eventTypes === null ? null : json_encode($eventTypes, JSON_UNESCAPED_SLASHES),
            'active' => 1,
            'rate_limit' => $rateLimit,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $stmt = $this->pdo()->prepare(
            'INSERT INTO endpoints (id,url,secret,event_types,active,rate_limit,created_at,updated_at)
             VALUES (:id,:url,:secret,:event_types,:active,:rate_limit,:created_at,:updated_at)',
        );
        $stmt->execute($row);
        return $this->presentEndpoint($row);
    }

    public function getEndpoint(string $id): ?array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM endpoints WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? null : $this->presentEndpoint($row);
    }

    public function listEndpoints(int $limit, int $offset): array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM endpoints ORDER BY created_at, id LIMIT :limit OFFSET :offset');
        $stmt->bindValue('limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue('offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        return array_map(fn(array $r) => $this->presentEndpoint($r), $stmt->fetchAll());
    }

    public function deactivateEndpoint(string $id): bool
    {
        $stmt = $this->pdo()->prepare("UPDATE endpoints SET active = 0, updated_at = :now WHERE id = :id");
        $stmt->execute(['now' => Database::now(), 'id' => $id]);
        return $stmt->rowCount() > 0;
    }

    /** @return array[] active endpoints subscribed to $type (null/empty list = all, '*' suffix = prefix) */
    public function matchingEndpoints(string $type, ?string $onlyEndpointId): array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM endpoints WHERE active = 1 ORDER BY created_at, id');
        $stmt->execute();
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $ep = $this->presentEndpoint($row);
            if ($onlyEndpointId !== null && $ep['id'] !== $onlyEndpointId) {
                continue;
            }
            $subscribed = $ep['event_types'];
            if ($subscribed === null || $subscribed === [] || $subscribed === ['*']) {
                $out[] = $ep;
                continue;
            }
            foreach ($subscribed as $pattern) {
                if ($pattern === $type || (str_ends_with($pattern, '*') && str_starts_with($type, substr($pattern, 0, -1)))) {
                    $out[] = $ep;
                    break;
                }
            }
        }
        return $out;
    }

    private function presentEndpoint(array $row): array
    {
        $types = $row['event_types'] ?? null;
        if (is_string($types) && $types !== '') {
            $decoded = json_decode($types, true);
            $types = is_array($decoded) ? $decoded : null;
        } elseif ($types === null || $types === '') {
            $types = null;
        }
        return [
            'id' => $row['id'],
            'url' => $row['url'],
            'secret' => $row['secret'],
            'event_types' => $types,
            'active' => (int)$row['active'] === 1,
            'rate_limit' => $row['rate_limit'] === null ? null : (int)$row['rate_limit'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }

    // ---------- Events + attempts ----------

    /**
     * @return array{event:array, attempts:array[], duplicate:bool}
     * @throws \InvalidArgumentException when a named endpoint does not exist / is inactive
     */
    public function createEvent(string $eventId, ?string $idempotencyKey, string $type, mixed $payload, ?string $endpointId): array
    {
        $existing = $this->findEventByIdempotency($idempotencyKey) ?? $this->findEvent($eventId);
        if ($existing !== null) {
            return ['event' => $existing, 'attempts' => $this->listAttempts($existing['id']), 'duplicate' => true];
        }
        if ($endpointId !== null) {
            $ep = $this->getEndpoint($endpointId);
            if ($ep === null) {
                throw new \InvalidArgumentException("Endpoint not found: {$endpointId}");
            }
            if (!$ep['active']) {
                throw new \InvalidArgumentException("Endpoint is inactive: {$endpointId}");
            }
        }
        $endpoints = $this->matchingEndpoints($type, $endpointId);
        $now = Database::now();
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO events (id,idempotency_key,type,payload,endpoint_id,created_at)
                 VALUES (:id,:key,:type,:payload,:endpoint_id,:created_at)',
            );
            $stmt->execute([
                'id' => $eventId,
                'key' => $idempotencyKey,
                'type' => $type,
                'payload' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'endpoint_id' => $endpointId,
                'created_at' => $now,
            ]);

            $attempts = [];
            $insert = $pdo->prepare(
                "INSERT INTO attempts (id,event_id,endpoint_id,attempt_number,parent_attempt_id,replay_of,status,response_code,latency_ms,error,next_attempt_at,claimed_at,attempted_at,created_at)
                 VALUES (:id,:event_id,:endpoint_id,1,NULL,NULL,'pending',NULL,NULL,NULL,:next,NULL,NULL,:created_at)",
            );
            foreach ($endpoints as $endpoint) {
                $attempt = [
                    'id' => Database::uuid(),
                    'event_id' => $eventId,
                    'endpoint_id' => $endpoint['id'],
                    'next' => $now,
                    'created_at' => $now,
                ];
                $insert->execute($attempt);
                $attempts[] = $this->attemptRow(array_merge($attempt, [
                    'attempt_number' => 1, 'parent_attempt_id' => null, 'replay_of' => null,
                    'status' => 'pending', 'response_code' => null, 'latency_ms' => null,
                    'error' => null, 'next_attempt_at' => $now, 'claimed_at' => null, 'attempted_at' => null,
                ]));
            }
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // Lost an idempotency race against a concurrent request: return the winner.
            $winner = $this->findEventByIdempotency($idempotencyKey) ?? $this->findEvent($eventId);
            if ($winner !== null) {
                return ['event' => $winner, 'attempts' => $this->listAttempts($winner['id']), 'duplicate' => true];
            }
            throw $e;
        }

        $event = $this->findEvent($eventId);
        return ['event' => $event ?? [], 'attempts' => $attempts, 'duplicate' => false];
    }

    public function findEvent(string $id): ?array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM events WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? null : $this->presentEvent($row);
    }

    public function findEventByIdempotency(?string $key): ?array
    {
        if ($key === null || $key === '') {
            return null;
        }
        $stmt = $this->pdo()->prepare('SELECT * FROM events WHERE idempotency_key = :key');
        $stmt->execute(['key' => $key]);
        $row = $stmt->fetch();
        return $row === false ? null : $this->presentEvent($row);
    }

    public function listEvents(int $limit, int $offset): array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM events ORDER BY created_at DESC, id DESC LIMIT :limit OFFSET :offset');
        $stmt->bindValue('limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue('offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        return array_map(fn(array $r) => $this->presentEvent($r), $stmt->fetchAll());
    }

    private function presentEvent(array $row): array
    {
        $payload = json_decode((string)$row['payload'], true);
        return [
            'id' => $row['id'],
            'idempotency_key' => $row['idempotency_key'],
            'type' => $row['type'],
            'payload' => $payload,
            'endpoint_id' => $row['endpoint_id'],
            'created_at' => $row['created_at'],
        ];
    }

    public function listAttempts(string $eventId): array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM attempts WHERE event_id = :id ORDER BY created_at, attempt_number');
        $stmt->execute(['id' => $eventId]);
        return array_map(fn(array $r) => $this->attemptRow($r), $stmt->fetchAll());
    }

    public function getAttempt(string $id): ?array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM attempts WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? null : $this->attemptRow($row);
    }

    /** Normalise types (PDO sqlite returns ints as ints, pgsql numeric strings differ). */
    public function attemptRow(array $row): array
    {
        return [
            'id' => $row['id'],
            'event_id' => $row['event_id'],
            'endpoint_id' => $row['endpoint_id'],
            'attempt_number' => (int)$row['attempt_number'],
            'parent_attempt_id' => $row['parent_attempt_id'],
            'replay_of' => $row['replay_of'],
            'status' => $row['status'],
            'response_code' => $row['response_code'] === null ? null : (int)$row['response_code'],
            'latency_ms' => $row['latency_ms'] === null ? null : (int)$row['latency_ms'],
            'error' => $row['error'],
            'next_attempt_at' => $row['next_attempt_at'],
            'claimed_at' => $row['claimed_at'],
            'attempted_at' => $row['attempted_at'],
            'created_at' => $row['created_at'],
        ];
    }

    // ---------- Worker claims ----------

    /**
     * Atomically claim one due attempt (status -> in_flight).
     * Postgres: SELECT ... FOR UPDATE SKIP LOCKED. SQLite: BEGIN IMMEDIATE.
     */
    public function claimNextAttempt(): ?array
    {
        $pdo = $this->pdo();
        $now = Database::now();
        $isPgsql = $this->db->driver() === 'pgsql';
        if (!$isPgsql) {
            $pdo->exec('BEGIN IMMEDIATE');
        } else {
            $pdo->beginTransaction();
        }
        try {
            $lock = $isPgsql ? ' FOR UPDATE SKIP LOCKED' : '';
            $stmt = $pdo->prepare(
                "SELECT a.* FROM attempts a
                 WHERE a.status IN ('pending','retry_scheduled')
                   AND (a.next_attempt_at IS NULL OR a.next_attempt_at <= :now)
                 ORDER BY a.next_attempt_at, a.created_at
                 LIMIT 1{$lock}",
            );
            $stmt->execute(['now' => $now]);
            $row = $stmt->fetch();
            if ($row === false) {
                $isPgsql ? $pdo->commit() : $pdo->exec('COMMIT');
                return null;
            }
            $upd = $pdo->prepare("UPDATE attempts SET status = 'in_flight', claimed_at = :now WHERE id = :id");
            $upd->execute(['now' => $now, 'id' => $row['id']]);
            $isPgsql ? $pdo->commit() : $pdo->exec('COMMIT');
            $row['status'] = 'in_flight';
            $row['claimed_at'] = $now;
            return $this->attemptRow($row);
        } catch (\Throwable $e) {
            if ($isPgsql && $pdo->inTransaction()) {
                $pdo->rollBack();
            } elseif (!$isPgsql) {
                try { $pdo->exec('ROLLBACK'); } catch (\Throwable) {}
            }
            throw $e;
        }
    }

    /** Workers that died mid-delivery leave rows in_flight forever; reclaim them to pending. */
    public function reclaimStaleClaims(int $staleSec): int
    {
        $cutoff = gmdate('Y-m-d\TH:i:s\Z', time() - $staleSec);
        $stmt = $this->pdo()->prepare(
            "UPDATE attempts SET status = 'pending', claimed_at = NULL, next_attempt_at = :now
             WHERE status = 'in_flight' AND claimed_at IS NOT NULL AND claimed_at < :cutoff",
        );
        $stmt->execute(['now' => Database::now(), 'cutoff' => $cutoff]);
        return $stmt->rowCount();
    }

    public function finishAttempt(string $id, string $status, ?int $code, ?int $latencyMs, ?string $error): void
    {
        $stmt = $this->pdo()->prepare(
            "UPDATE attempts SET status = :status, response_code = :code, latency_ms = :latency,
             error = :error, attempted_at = :now, next_attempt_at = NULL, claimed_at = NULL WHERE id = :id",
        );
        $stmt->execute([
            'status' => $status, 'code' => $code, 'latency' => $latencyMs,
            'error' => $error, 'now' => Database::now(), 'id' => $id,
        ]);
    }

    public function scheduleRetry(array $failedAttempt, int $nextAttemptNumber, string $nextAt): array
    {
        $now = Database::now();
        $row = [
            'id' => Database::uuid(),
            'event_id' => $failedAttempt['event_id'],
            'endpoint_id' => $failedAttempt['endpoint_id'],
            'attempt_number' => $nextAttemptNumber,
            'parent_attempt_id' => $failedAttempt['id'],
            'replay_of' => $failedAttempt['replay_of'],
            'status' => 'retry_scheduled',
            'response_code' => null,
            'latency_ms' => null,
            'error' => null,
            'next_attempt_at' => $nextAt,
            'claimed_at' => null,
            'attempted_at' => null,
            'created_at' => $now,
        ];
        $stmt = $this->pdo()->prepare(
            'INSERT INTO attempts (id,event_id,endpoint_id,attempt_number,parent_attempt_id,replay_of,status,response_code,latency_ms,error,next_attempt_at,claimed_at,attempted_at,created_at)
             VALUES (:id,:event_id,:endpoint_id,:attempt_number,:parent_attempt_id,:replay_of,:status,NULL,NULL,NULL,:next_attempt_at,NULL,NULL,:created_at)',
        );
        $stmt->execute([
            'id' => $row['id'], 'event_id' => $row['event_id'], 'endpoint_id' => $row['endpoint_id'],
            'attempt_number' => $row['attempt_number'], 'parent_attempt_id' => $row['parent_attempt_id'],
            'replay_of' => $row['replay_of'], 'status' => $row['status'],
            'next_attempt_at' => $row['next_attempt_at'], 'created_at' => $row['created_at'],
        ]);
        return $this->attemptRow($row);
    }

    public function postponeAttempt(string $id, string $nextAt): void
    {
        $stmt = $this->pdo()->prepare(
            "UPDATE attempts SET status = 'retry_scheduled', claimed_at = NULL, next_attempt_at = :next WHERE id = :id",
        );
        $stmt->execute(['next' => $nextAt, 'id' => $id]);
    }

    /** Other deliveries started for this endpoint in the last minute (per-endpoint limiter). */
    public function deliveriesStartedLastMinute(string $endpointId, string $excludeAttemptId): int
    {
        $since = gmdate('Y-m-d\TH:i:s\Z', time() - 60);
        $stmt = $this->pdo()->prepare(
            "SELECT COUNT(*) AS c FROM attempts
             WHERE endpoint_id = :ep AND id <> :exclude
               AND ((attempted_at IS NOT NULL AND attempted_at >= :since)
                    OR (status = 'in_flight' AND claimed_at IS NOT NULL AND claimed_at >= :since))",
        );
        $stmt->execute(['ep' => $endpointId, 'exclude' => $excludeAttemptId, 'since' => $since]);
        $row = $stmt->fetch();
        return (int)($row['c'] ?? 0);
    }

    // ---------- DLQ ----------

    public function addToDlq(array $attempt, string $reason): array
    {
        $now = Database::now();
        $row = [
            'id' => Database::uuid(),
            'attempt_id' => $attempt['id'],
            'event_id' => $attempt['event_id'],
            'endpoint_id' => $attempt['endpoint_id'],
            'reason' => $reason,
            'replayed_at' => null,
            'created_at' => $now,
        ];
        $stmt = $this->pdo()->prepare(
            'INSERT INTO dlq (id,attempt_id,event_id,endpoint_id,reason,replayed_at,created_at)
             VALUES (:id,:attempt_id,:event_id,:endpoint_id,:reason,NULL,:created_at)',
        );
        $stmt->execute([
            'id' => $row['id'], 'attempt_id' => $row['attempt_id'], 'event_id' => $row['event_id'],
            'endpoint_id' => $row['endpoint_id'], 'reason' => $row['reason'], 'created_at' => $row['created_at'],
        ]);
        return $row;
    }

    public function listDlq(bool $pendingOnly, int $limit, int $offset): array
    {
        $where = $pendingOnly ? 'WHERE replayed_at IS NULL' : '';
        $stmt = $this->pdo()->prepare("SELECT * FROM dlq {$where} ORDER BY created_at DESC, id DESC LIMIT :limit OFFSET :offset");
        $stmt->bindValue('limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue('offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        return array_map(fn(array $r) => $this->presentDlq($r), $stmt->fetchAll());
    }

    public function getDlq(string $id): ?array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM dlq WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? null : $this->presentDlq($row);
    }

    public function markDlqReplayed(string $id): void
    {
        $stmt = $this->pdo()->prepare('UPDATE dlq SET replayed_at = :now WHERE id = :id');
        $stmt->execute(['now' => Database::now(), 'id' => $id]);
    }

    public function deleteDlq(string $id): bool
    {
        $stmt = $this->pdo()->prepare('DELETE FROM dlq WHERE id = :id');
        $stmt->execute(['id' => $id]);
        return $stmt->rowCount() > 0;
    }

    private function presentDlq(array $row): array
    {
        return [
            'id' => $row['id'],
            'attempt_id' => $row['attempt_id'],
            'event_id' => $row['event_id'],
            'endpoint_id' => $row['endpoint_id'],
            'reason' => $row['reason'],
            'replayed_at' => $row['replayed_at'],
            'created_at' => $row['created_at'],
        ];
    }

    /**
     * Replay = a brand-new Attempt row (attempt_number resets to 1,
     * replay_of points at the dead attempt) so delivery history is preserved.
     */
    public function replayDlq(array $dlqEntry): array
    {
        $now = Database::now();
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            // Re-read under lock semantics of the driver: bail out if already replayed.
            $fresh = $this->getDlq($dlqEntry['id']);
            if ($fresh === null || $fresh['replayed_at'] !== null) {
                $pdo->rollBack();
                throw new \DomainException('DLQ entry already replayed');
            }
            $row = [
                'id' => Database::uuid(),
                'event_id' => $dlqEntry['event_id'],
                'endpoint_id' => $dlqEntry['endpoint_id'],
                'attempt_number' => 1,
                'parent_attempt_id' => $dlqEntry['attempt_id'],
                'replay_of' => $dlqEntry['attempt_id'],
                'status' => 'pending',
                'response_code' => null,
                'latency_ms' => null,
                'error' => null,
                'next_attempt_at' => $now,
                'claimed_at' => null,
                'attempted_at' => null,
                'created_at' => $now,
            ];
            $stmt = $pdo->prepare(
                'INSERT INTO attempts (id,event_id,endpoint_id,attempt_number,parent_attempt_id,replay_of,status,response_code,latency_ms,error,next_attempt_at,claimed_at,attempted_at,created_at)
                 VALUES (:id,:event_id,:endpoint_id,:attempt_number,:parent_attempt_id,:replay_of,:status,NULL,NULL,NULL,:next_attempt_at,NULL,NULL,:created_at)',
            );
            $stmt->execute([
                'id' => $row['id'], 'event_id' => $row['event_id'], 'endpoint_id' => $row['endpoint_id'],
                'attempt_number' => $row['attempt_number'], 'parent_attempt_id' => $row['parent_attempt_id'],
                'replay_of' => $row['replay_of'], 'status' => $row['status'],
                'next_attempt_at' => $row['next_attempt_at'], 'created_at' => $row['created_at'],
            ]);
            $this->markDlqReplayed($dlqEntry['id']);
            $pdo->commit();
            return $this->attemptRow($row);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    // ---------- Metrics (derived from DB, no in-memory counters to lose) ----------

    public function metricsSnapshot(): array
    {
        $pdo = $this->pdo();
        $count = function (string $sql, array $params = []) use ($pdo): int {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $row = $stmt->fetch();
            return (int)($row['c'] ?? 0);
        };
        $byStatus = [];
        $stmt = $pdo->query('SELECT status, COUNT(*) AS c FROM attempts GROUP BY status');
        foreach ($stmt->fetchAll() as $r) {
            $byStatus[$r['status']] = (int)$r['c'];
        }
        // One aggregate pass: total/sum plus cumulative histogram buckets
        // (index i corresponds to Metrics::BUCKET_SECONDS[i]).
        $bucketSelect = '';
        foreach (Metrics::BUCKET_SECONDS as $i => $seconds) {
            $ms = (int)round($seconds * 1000);
            $bucketSelect .= ", COALESCE(SUM(CASE WHEN latency_ms <= {$ms} THEN 1 ELSE 0 END),0) AS b{$i}";
        }
        $latency = $pdo->query(
            "SELECT COUNT(latency_ms) AS c, COALESCE(SUM(latency_ms),0) AS s{$bucketSelect} FROM attempts WHERE latency_ms IS NOT NULL",
        )->fetch();
        $bucketCounts = [];
        foreach (Metrics::BUCKET_SECONDS as $i => $seconds) {
            $bucketCounts[] = (int)($latency["b{$i}"] ?? 0);
        }
        return [
            'events_total' => $count('SELECT COUNT(*) AS c FROM events'),
            'attempts_by_status' => $byStatus,
            'delivered_total' => $byStatus['delivered'] ?? 0,
            'failed_total' => $byStatus['failed'] ?? 0,
            'pending_gauge' => ($byStatus['pending'] ?? 0) + ($byStatus['retry_scheduled'] ?? 0) + ($byStatus['in_flight'] ?? 0),
            'dlq_pending' => $count('SELECT COUNT(*) AS c FROM dlq WHERE replayed_at IS NULL'),
            'dlq_total' => $count('SELECT COUNT(*) AS c FROM dlq'),
            'endpoints_active' => $count('SELECT COUNT(*) AS c FROM endpoints WHERE active = 1'),
            'latency_count' => (int)($latency['c'] ?? 0),
            'latency_sum_ms' => (float)($latency['s'] ?? 0),
            'latency_bucket_counts' => $bucketCounts,
        ];
    }
}
