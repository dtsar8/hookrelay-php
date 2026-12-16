<?php
declare(strict_types=1);

namespace App;

/**
 * HTTP layer (the PHP equivalent of the axum Router in the Rust spec).
 * handle() is transport-agnostic: method + path + lowercase headers + raw body
 * in, [status, headers, body] out — which keeps unit tests honest.
 * The only streaming route is SSE (see $response['streamed']).
 */
final class App
{
    public function __construct(
        private readonly Config $config,
        private readonly Database $db,
        private readonly Store $store,
    ) {}

    /**
     * @param array<string,string> $headers lowercase header names
     * @param array<string,mixed> $query
     * @return array{status:int, headers:array<string,string>, body:string, streamed:bool}
     */
    public function handle(string $method, string $path, array $headers, string $rawBody = '', array $query = []): array
    {
        $method = strtoupper($method);
        $path = '/' . trim($path, '/');
        if ($path !== '/' && !in_array($method, ['GET', 'POST', 'DELETE', 'PATCH'], true)) {
            return $this->error(405, 'method_not_allowed', "Method {$method} not allowed");
        }

        $openRoute = $path === '/health' || $path === '/';
        if ($this->config->apiKey !== '' && !$openRoute && !$this->authorized($headers)) {
            return $this->error(401, 'unauthorized', 'Missing or invalid API key (Authorization: Bearer <API_KEY>)');
        }

        // Health / index
        if ($method === 'GET' && $path === '/health') {
            return $this->json(200, ['ok' => true, 'service' => 'rusthook-php', 'time' => Database::now()]);
        }
        if ($method === 'GET' && $path === '/') {
            return $this->json(200, [
                'service' => 'rusthook-php',
                'description' => 'Self-hosted webhook delivery service. PHP + Postgres (SQLite for dev).',
                'routes' => [
                    'POST /endpoints', 'GET /endpoints', 'GET /endpoints/:id', 'DELETE /endpoints/:id',
                    'POST /events', 'GET /events', 'GET /events/:id', 'GET /events/:id/attempts',
                    'GET /dlq', 'POST /dlq/:id/replay', 'DELETE /dlq/:id',
                    'GET /metrics', 'GET /health',
                ],
            ]);
        }

        // Endpoints
        if ($method === 'POST' && $path === '/endpoints') {
            return $this->createEndpoint($rawBody);
        }
        if ($method === 'GET' && $path === '/endpoints') {
            [$limit, $offset] = $this->pagination($query);
            $list = array_map(fn(array $e) => $this->publicEndpoint($e), $this->store->listEndpoints($limit, $offset));
            return $this->json(200, ['endpoints' => $list]);
        }
        if (preg_match('#^/endpoints/([^/]+)$#', $path, $m)) {
            $endpoint = $this->store->getEndpoint(urldecode($m[1]));
            if ($endpoint === null) {
                return $this->error(404, 'not_found', 'Endpoint not found');
            }
            if ($method === 'GET') {
                return $this->json(200, ['endpoint' => $this->publicEndpoint($endpoint)]);
            }
            if ($method === 'DELETE') {
                $this->store->deactivateEndpoint($endpoint['id']);
                $endpoint['active'] = false;
                return $this->json(200, ['endpoint' => $this->publicEndpoint($endpoint)]);
            }
            return $this->error(405, 'method_not_allowed', 'Only GET/DELETE on /endpoints/:id');
        }

        // Events
        if ($method === 'POST' && $path === '/events') {
            return $this->createEvent($headers, $rawBody);
        }
        if ($method === 'GET' && $path === '/events') {
            [$limit, $offset] = $this->pagination($query);
            return $this->json(200, ['events' => $this->store->listEvents($limit, $offset)]);
        }
        if (preg_match('#^/events/([^/]+)/attempts$#', $path, $m)) {
            $eventId = urldecode($m[1]);
            if ($method !== 'GET') {
                return $this->error(405, 'method_not_allowed', 'Only GET on /events/:id/attempts');
            }
            if ($this->store->findEvent($eventId) === null) {
                return $this->error(404, 'not_found', 'Event not found');
            }
            $wantsSse = str_contains($headers['accept'] ?? '', 'text/event-stream')
                || (($query['stream'] ?? '') === '1' || (($query['stream'] ?? '') === 'true'));
            if ($wantsSse) {
                $maxSeconds = max(1, min(120, (int)($query['max_seconds'] ?? 25)));
                return $this->streamAttempts($eventId, $maxSeconds);
            }
            return $this->json(200, ['event_id' => $eventId, 'attempts' => $this->store->listAttempts($eventId)]);
        }
        if (preg_match('#^/events/([^/]+)$#', $path, $m)) {
            if ($method !== 'GET') {
                return $this->error(405, 'method_not_allowed', 'Only GET on /events/:id');
            }
            $event = $this->store->findEvent(urldecode($m[1]));
            if ($event === null) {
                return $this->error(404, 'not_found', 'Event not found');
            }
            return $this->json(200, [
                'event' => $event,
                'attempts' => $this->store->listAttempts($event['id']),
            ]);
        }

        // DLQ
        if ($method === 'GET' && $path === '/dlq') {
            [$limit, $offset] = $this->pagination($query);
            $status = (string)($query['status'] ?? 'pending');
            return $this->json(200, ['dlq' => $this->store->listDlq($status !== 'all', $limit, $offset)]);
        }
        if (preg_match('#^/dlq/([^/]+)/replay$#', $path, $m)) {
            if ($method !== 'POST') {
                return $this->error(405, 'method_not_allowed', 'Only POST on /dlq/:id/replay');
            }
            $entry = $this->store->getDlq(urldecode($m[1]));
            if ($entry === null) {
                return $this->error(404, 'not_found', 'DLQ entry not found');
            }
            if ($entry['replayed_at'] !== null) {
                return $this->error(409, 'already_replayed', 'DLQ entry already replayed');
            }
            try {
                $attempt = $this->store->replayDlq($entry);
            } catch (\DomainException $e) {
                return $this->error(409, 'already_replayed', $e->getMessage());
            }
            return $this->json(201, ['dlq_id' => $entry['id'], 'attempt' => $attempt]);
        }
        if (preg_match('#^/dlq/([^/]+)$#', $path, $m)) {
            if ($method !== 'DELETE') {
                return $this->error(405, 'method_not_allowed', 'Only DELETE on /dlq/:id');
            }
            if (!$this->store->deleteDlq(urldecode($m[1]))) {
                return $this->error(404, 'not_found', 'DLQ entry not found');
            }
            return ['status' => 204, 'headers' => [], 'body' => '', 'streamed' => false];
        }

        if ($method === 'GET' && $path === '/metrics') {
            $body = Metrics::render($this->store->metricsSnapshot());
            return [
                'status' => 200,
                'headers' => ['Content-Type' => 'text/plain; version=0.0.4; charset=utf-8'],
                'body' => $body,
                'streamed' => false,
            ];
        }

        return $this->error(404, 'not_found', "No route for {$method} {$path}");
    }

    // ---------- Handlers ----------

    private function authorized(array $headers): bool
    {
        $auth = $headers['authorization'] ?? '';
        $given = str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : ($headers['x-api-key'] ?? '');
        return hash_equals($this->config->apiKey, trim($given));
    }

    private function createEndpoint(string $rawBody): array
    {
        $in = $this->jsonObject($rawBody);
        if ($in === null) {
            return $this->error(422, 'invalid_body', 'Body must be a JSON object');
        }
        $url = $in['url'] ?? null;
        if (!is_string($url) || $url === '') {
            return $this->error(422, 'invalid_url', 'Field "url" (string) is required');
        }
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return $this->error(422, 'invalid_url', 'URL must be http(s)://host/...');
        }
        $host = trim($parts['host'], '[]');
        if (!$this->config->allowPrivateUrls && filter_var($host, FILTER_VALIDATE_IP) && Ssrf::isPrivateOrReserved($host)) {
            return $this->error(422, 'invalid_url', 'Refusing private/reserved IP literal (set ALLOW_PRIVATE_URLS=1 for local dev)');
        }
        $secret = $in['secret'] ?? null;
        if ($secret !== null && (!is_string($secret) || strlen($secret) < 8)) {
            return $this->error(422, 'invalid_secret', 'Secret, when given, must be a string of at least 8 chars');
        }
        $secret ??= bin2hex(random_bytes(24));

        $eventTypes = $in['event_types'] ?? $in['events'] ?? $in['subscriptions'] ?? null;
        if ($eventTypes !== null) {
            if (!is_array($eventTypes)) {
                return $this->error(422, 'invalid_event_types', 'event_types must be an array of strings (or omitted = all)');
            }
            foreach ($eventTypes as $t) {
                if (!is_string($t) || $t === '') {
                    return $this->error(422, 'invalid_event_types', 'event_types entries must be non-empty strings');
                }
            }
            $eventTypes = array_values($eventTypes);
        }
        $rateLimit = $in['rate_limit'] ?? null;
        if ($rateLimit !== null && (!is_int($rateLimit) || $rateLimit < 1)) {
            return $this->error(422, 'invalid_rate_limit', 'rate_limit must be a positive int (deliveries per minute) or null');
        }

        $endpoint = $this->store->createEndpoint($url, $secret, $eventTypes, $rateLimit);
        // The secret is revealed exactly once, at creation, so the receiver can verify.
        return $this->json(201, ['endpoint' => $endpoint]);
    }

    private function createEvent(array $headers, string $rawBody): array
    {
        $in = $this->jsonObject($rawBody);
        if ($in === null) {
            return $this->error(422, 'invalid_body', 'Body must be a JSON object');
        }
        $type = $in['type'] ?? $in['event_type'] ?? null;
        if (!is_string($type) || $type === '' || strlen($type) > 128
            || !preg_match('/^[A-Za-z0-9._\-*\/]+$/', $type)) {
            return $this->error(422, 'invalid_type', 'Field "type" is required (<=128 chars, letters/digits/./_/-/*)');
        }
        if (!array_key_exists('payload', $in) && !array_key_exists('data', $in)) {
            return $this->error(422, 'invalid_payload', 'Field "payload" (any JSON value) is required');
        }
        $payload = array_key_exists('payload', $in) ? $in['payload'] : $in['data'];

        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            return $this->error(422, 'invalid_payload', 'Payload is not JSON-encodable');
        }
        if (strlen($encoded) > $this->config->maxPayloadBytes) {
            return $this->error(413, 'payload_too_large', 'Payload exceeds MAX_PAYLOAD_BYTES=' . $this->config->maxPayloadBytes);
        }

        $endpointId = $in['endpoint_id'] ?? null;
        if ($endpointId !== null && !is_string($endpointId)) {
            return $this->error(422, 'invalid_endpoint', 'endpoint_id must be a string or null');
        }
        $eventId = $in['event_id'] ?? $in['id'] ?? Database::uuid();
        if (!is_string($eventId) || $eventId === '' || strlen($eventId) > 128) {
            return $this->error(422, 'invalid_event_id', 'event_id must be a non-empty string <=128 chars');
        }
        $idempotencyKey = $headers['idempotency-key'] ?? $in['idempotency_key'] ?? null;
        if ($idempotencyKey !== null && (!is_string($idempotencyKey) || strlen($idempotencyKey) > 255)) {
            return $this->error(422, 'invalid_idempotency_key', 'Idempotency-Key must be a string <=255 chars');
        }

        try {
            $result = $this->store->createEvent($eventId, $idempotencyKey, $type, $payload, $endpointId);
        } catch (\InvalidArgumentException $e) {
            $status = str_contains($e->getMessage(), 'not found') ? 404 : 422;
            return $this->error($status, 'invalid_endpoint', $e->getMessage());
        }

        return $this->json($result['duplicate'] ? 200 : 201, [
            'event' => $result['event'],
            'attempts' => $result['attempts'],
            'duplicate' => $result['duplicate'],
        ]);
    }

    /** SSE: push attempts whenever they change; close when all terminal or after $maxSeconds. */
    private function streamAttempts(string $eventId, int $maxSeconds): array
    {
        if (PHP_SAPI !== 'cli') {
            header('Content-Type: text/event-stream');
            header('Cache-Control: no-cache');
            header('X-Accel-Buffering: no');
        }
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        $deadline = time() + $maxSeconds;
        $lastHash = '';
        $lastHeartbeat = time();
        $emit = function (array $payload) use ($eventId): void {
            echo 'event: attempts' . "\n";
            echo 'id: ' . $eventId . "\n";
            echo 'data: ' . json_encode(['event_id' => $eventId, 'attempts' => $payload], JSON_UNESCAPED_SLASHES) . "\n\n";
            flush();
        };
        $emit($this->store->listAttempts($eventId));
        $lastHash = hash('sha256', json_encode($this->store->listAttempts($eventId)) ?: '');

        while (time() < $deadline) {
            if (PHP_SAPI !== 'cli' && connection_aborted()) {
                break;
            }
            $attempts = $this->store->listAttempts($eventId);
            $hash = hash('sha256', json_encode($attempts) ?: '');
            if ($hash !== $lastHash) {
                $emit($attempts);
                $lastHash = $hash;
                $lastHeartbeat = time();
            } elseif (time() - $lastHeartbeat >= 15) {
                echo ": heartbeat\n\n";
                flush();
                $lastHeartbeat = time();
            }
            // Terminal = nothing left that a worker could still pick up.
            $open = false;
            foreach ($attempts as $a) {
                if (in_array($a['status'], ['pending', 'in_flight', 'retry_scheduled'], true)) {
                    $open = true;
                    break;
                }
            }
            if (!$open && $attempts !== []) {
                break;
            }
            usleep(500_000);
        }
        echo "event: done\ndata: " . json_encode(['event_id' => $eventId]) . "\n\n";
        flush();

        return [
            'status' => 200,
            'headers' => ['Content-Type' => 'text/event-stream', 'Cache-Control' => 'no-cache'],
            'body' => '',
            'streamed' => true,
        ];
    }

    // ---------- Helpers ----------

    /** Never leak endpoint secrets after creation. */
    private function publicEndpoint(array $endpoint): array
    {
        $endpoint['secret_set'] = isset($endpoint['secret']);
        unset($endpoint['secret']);
        return $endpoint;
    }

    /** @return array{0:int,1:int} [limit, offset] */
    private function pagination(array $query): array
    {
        $limit = max(1, min(200, (int)($query['limit'] ?? 50)));
        $offset = max(0, (int)($query['offset'] ?? 0));
        return [$limit, $offset];
    }

    private function jsonObject(string $raw): ?array
    {
        if (trim($raw) === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    private function json(int $status, array $data): array
    {
        return [
            'status' => $status,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
            'streamed' => false,
        ];
    }

    private function error(int $status, string $code, string $message): array
    {
        return $this->json($status, ['error' => ['code' => $code, 'message' => $message]]);
    }
}
