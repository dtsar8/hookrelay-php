<?php
declare(strict_types=1);

namespace App;

/**
 * Delivery worker. Run as a long-lived CLI process (`php worker.php --loop`);
 * scale horizontally by starting more processes — Postgres SKIP LOCKED
 * (SQLite: BEGIN IMMEDIATE) makes claims safe across workers.
 * At-least-once semantics: a worker that dies mid-request is reclaimed and
 * the attempt may be delivered twice; receivers must dedupe on X-Event-Id.
 */
final class Worker
{
    public function __construct(
        private readonly Config $config,
        private readonly Store $store,
        private readonly HttpClient $http = new HttpClient(),
    ) {}

    /** Process at most one due attempt. Returns a summary array (processed=false when idle). */
    public function runOnce(): array
    {
        $reclaimed = $this->store->reclaimStaleClaims($this->config->staleClaimSec);
        if ($reclaimed > 0) {
            Logger::log('warn', 'reclaimed stale in-flight attempts', ['count' => $reclaimed]);
        }

        $attempt = $this->store->claimNextAttempt();
        if ($attempt === null) {
            return ['processed' => false];
        }

        $endpoint = $this->store->getEndpoint($attempt['endpoint_id']);
        if ($endpoint === null) {
            $this->store->finishAttempt($attempt['id'], 'failed', null, null, 'endpoint not found');
            $this->deadLetter($attempt, 'endpoint not found');
            return ['processed' => true, 'attempt_id' => $attempt['id'], 'outcome' => 'dlq'];
        }

        // Per-endpoint rate limit: max N delivery starts per minute.
        if ($endpoint['rate_limit'] !== null && $endpoint['rate_limit'] > 0) {
            $started = $this->store->deliveriesStartedLastMinute($endpoint['id'], $attempt['id']);
            if ($started >= $endpoint['rate_limit']) {
                $nextAt = gmdate('Y-m-d\TH:i:s\Z', time() + 60);
                $this->store->postponeAttempt($attempt['id'], $nextAt);
                Logger::log('info', 'rate-limited, postponed', [
                    'attempt_id' => $attempt['id'], 'endpoint_id' => $endpoint['id'], 'next_attempt_at' => $nextAt,
                ]);
                return ['processed' => true, 'attempt_id' => $attempt['id'], 'outcome' => 'postponed', 'next_attempt_at' => $nextAt];
            }
        }

        $event = $this->store->findEvent($attempt['event_id']);
        if ($event === null) {
            $this->store->finishAttempt($attempt['id'], 'failed', null, null, 'event not found');
            $this->deadLetter($attempt, 'event not found');
            return ['processed' => true, 'attempt_id' => $attempt['id'], 'outcome' => 'dlq'];
        }

        $body = self::envelope($event);
        $timestamp = time();
        $headers = [
            'Content-Type' => 'application/json',
            'X-Signature' => Hmac::sign($endpoint['secret'], $timestamp, $body),
            'X-Timestamp' => (string)$timestamp,
            'X-Event-Id' => $event['id'],
            'X-Event-Type' => $event['type'],
            'X-Attempt-Id' => $attempt['id'],
            'X-Attempt-Number' => (string)$attempt['attempt_number'],
        ];

        try {
            Ssrf::assertUrlAllowed($endpoint['url'], $this->config->allowPrivateUrls);
            $result = $this->http->post($endpoint['url'], $body, $headers, $this->config->requestTimeoutSec);
            $error = $result['error'];
            $code = $result['status'];
            if ($error === null && $code !== null && $code >= 200 && $code < 300) {
                $this->store->finishAttempt($attempt['id'], 'delivered', $code, $result['latency_ms'], null);
                Logger::log('info', 'delivered', [
                    'attempt_id' => $attempt['id'], 'event_id' => $event['id'],
                    'endpoint_id' => $endpoint['id'], 'status_code' => $code, 'latency_ms' => $result['latency_ms'],
                ]);
                return ['processed' => true, 'attempt_id' => $attempt['id'], 'outcome' => 'delivered', 'status_code' => $code];
            }
            $error ??= $code === null ? 'no response' : "HTTP {$code}";
        } catch (\Throwable $e) {
            $error = $e->getMessage();
            $code = null;
            $result = ['latency_ms' => null];
        }

        // Failure path: retry with backoff, or DLQ when attempts are exhausted.
        $this->store->finishAttempt($attempt['id'], 'failed', $code, $result['latency_ms'] ?? null, $error);
        $isReplay = $attempt['replay_of'] !== null;
        $maxAttempts = $this->config->maxAttempts;
        if ($attempt['attempt_number'] < $maxAttempts) {
            $delay = Retry::delayForAttempt($attempt['attempt_number'], $this->config->retrySchedule, $this->config->jitterPercent);
            $nextAt = gmdate('Y-m-d\TH:i:s\Z', time() + $delay);
            $next = $this->store->scheduleRetry($attempt, $attempt['attempt_number'] + 1, $nextAt);
            Logger::log('warn', 'delivery failed, retry scheduled', [
                'attempt_id' => $attempt['id'], 'next_attempt_id' => $next['id'],
                'endpoint_id' => $endpoint['id'], 'error' => $error, 'next_attempt_at' => $nextAt,
            ]);
            return ['processed' => true, 'attempt_id' => $attempt['id'], 'outcome' => 'retry_scheduled', 'next_attempt_at' => $nextAt, 'error' => $error];
        }

        $this->deadLetter($attempt, (string)$error);
        Logger::log('error', 'delivery failed, moved to DLQ', [
            'attempt_id' => $attempt['id'], 'event_id' => $event['id'],
            'endpoint_id' => $endpoint['id'], 'error' => $error, 'replay' => $isReplay,
        ]);
        return ['processed' => true, 'attempt_id' => $attempt['id'], 'outcome' => 'dlq', 'error' => $error];
    }

    private function deadLetter(array $attempt, string $reason): void
    {
        try {
            $this->store->addToDlq($attempt, $reason);
        } catch (\Throwable $e) {
            // Unique constraint on attempt_id: already dead-lettered (e.g. reclaim race).
            Logger::log('warn', 'DLQ insert skipped: ' . $e->getMessage(), ['attempt_id' => $attempt['id']]);
        }
    }

    /** Body actually delivered (and signed): stable envelope around the stored payload. */
    public static function envelope(array $event): string
    {
        $json = json_encode([
            'id' => $event['id'],
            'type' => $event['type'],
            'created_at' => $event['created_at'],
            'data' => $event['payload'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return $json === false ? '{}' : $json;
    }
}
