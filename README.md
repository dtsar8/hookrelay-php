# hookrelay-php

[![CI](https://github.com/dtsar8/hookrelay-php/actions/workflows/ci.yml/badge.svg)](https://github.com/dtsar8/hookrelay-php/actions/workflows/ci.yml)

> Self-hosted webhook delivery service. One PHP app + Postgres. Retries, DLQ, HMAC signatures, real-time delivery status.

PHP implementation of the same webhook delivery service as the Rust reference: accepts events, fan-out to endpoints, async delivery by a background worker, retry with exponential backoff, DLQ with replay, HMAC signatures, idempotency, SSE status stream, rate limiting and Prometheus metrics. All application code is **~1 600 lines of PHP** and 52 lines of SQL migrations — no external packages required (composer not needed).

| Rust reference | PHP equivalent |
|---|---|
| `tokio` + `axum` Router | `php -S` (dev) / php-fpm + front controller `public/index.php`, routing in `src/App.php` |
| `sqlx` (Postgres) | PDO (`pdo_pgsql` in production, `pdo_sqlite` for local dev/tests) |
| `reqwest` | `src/HttpClient.php`: ext-curl with stream fallback |
| Worker pool, `FOR UPDATE SKIP LOCKED` | CLI worker `worker.php --loop`; on Postgres same `FOR UPDATE SKIP LOCKED`, on SQLite — `BEGIN IMMEDIATE`. Scale = multiple processes/containers |
| SSE / Prometheus | `GET /events/:id/attempts` (SSE) and `GET /metrics` built-in |

## Quick start

### Docker (Postgres + app + worker)

```bash
docker compose up --build
curl localhost:18080/health   # host port via APP_PORT (default 18080)
```

> **Docker quirks:**
> - SSRF bypass env var is **`ALLOW_PRIVATE_URLS=1`** (other impls use `ALLOW_PRIVATE_ENDPOINTS=1`).
> - `POST /endpoints` returns `{"endpoint": {"id": ...}}` — other impls return a flat `{"id": ...}`.
> - Idempotent replay returns `{"duplicate": true}` — other impls return the original event object.
> - Delivery attempts are under key `"attempts"` — other impls use `"deliveries"`.
> - See [impl-quirks.md](https://github.com/dtsar8/hookrelay/blob/main/docs/impl-quirks.md) for the full cross-impl reference.

### Local, without Docker (SQLite)

Requires PHP >= 8.2 and `pdo_sqlite` (or `pdo_pgsql` + `DB_DSN`/`DATABASE_URL`).

```bash
php -S localhost:18080 -t public public/index.php   # API, terminal 1
php worker.php --loop                               # delivery worker, terminal 2
php tests/run_tests.php                             # tests (unit + integration)
```

> PHP built-in server is for development only. In production: php-fpm/FrankenPHP behind nginx, worker as a separate process, Postgres required.

## API

| Method | Path | Description |
|---|---|---|
| `POST` | `/endpoints` | Register a webhook URL + secret. `secret` is returned **once** at creation (masked everywhere else); auto-generated if not provided |
| `GET` | `/endpoints`, `/endpoints/:id` | List / single endpoint (secret not exposed) |
| `DELETE` | `/endpoints/:id` | Deactivate |
| `POST` | `/events` | Accept event → fan-out to endpoints → attempts set to `pending` |
| `GET` | `/events`, `/events/:id` | Events; single event includes its attempts |
| `GET` | `/events/:id/attempts` | JSON list of attempts; with `Accept: text/event-stream` or `?stream=1` — SSE |
| `GET` | `/dlq?status=pending\|all` | Dead-letter queue (default: only non-replayed entries) |
| `POST` | `/dlq/:id/replay` | Replay: creates a **new** attempt row (`attempt_number=1`, `replay_of` → dead attempt), history preserved |
| `DELETE` | `/dlq/:id` | Purge a single DLQ entry |
| `GET` | `/metrics` | Prometheus text format |
| `GET` | `/health` | `{"ok":true,...}` |

### Examples

```bash
# 1. Register an endpoint (event_types is optional = all events; wildcard suffix "*" supported)
curl -s localhost:18080/endpoints -d '{
  "url": "https://example.com/hooks/orders",
  "secret": "test-secret-123",
  "event_types": ["order.*"],
  "rate_limit": 60
}'
# -> 201 {"endpoint": {"id": "...", "secret": "test-secret-123", ...}}

# 2. Send an event (idempotency via header or idempotency_key / event_id field)
curl -s localhost:18080/events \
  -H 'Idempotency-Key: order-42-created' \
  -d '{"type": "order.created", "payload": {"order": 42}}'
# -> 201 {"event": {...}, "attempts": [{"status": "pending", ...}], "duplicate": false}
# Repeat with same key -> 200 {"duplicate": true, ...} no new attempts

# 3. Real-time status stream
curl -N localhost:18080/events/<event-id>/attempts -H 'Accept: text/event-stream'

# 4. DLQ
curl -s localhost:18080/dlq
curl -s -X POST localhost:18080/dlq/<dlq-id>/replay
```

The `endpoint_id` field in an event routes delivery to a single endpoint; without it the event is fanned out to all active endpoints subscribed to that `type`.

### Delivery format and signature

Body envelope: `{"id", "type", "created_at", "data"}`. Headers:

```
X-Signature: v1=<hex hmac-sha256>   # over "{X-Timestamp}.{rawBody}" with the endpoint secret
X-Timestamp: 1700000000
X-Event-Id / X-Event-Type / X-Attempt-Id / X-Attempt-Number
```

Receiver-side verification (PHP):

```php
$expected = 'v1=' . hash_hmac('sha256', $_SERVER['HTTP_X_TIMESTAMP'] . '.' . file_get_contents('php://input'), $secret);
hash_equals($expected, $_SERVER['HTTP_X_SIGNATURE']);
```

## Delivery: retry, DLQ, state machine

```
pending → in_flight → delivered
                      ↘ failed → retry_scheduled (new attempt row) → in_flight → ...
                      ↘ failed → dlq (terminal, after MAX_ATTEMPTS)
```

| Attempt after failure | Default delay |
|---|---|
| 1 | 5 s |
| 2 | 5 min |
| 3 | 30 min |
| 4 | 2 h |
| 5 | 5 h |
| 6 | 10 h |

7 attempts total (`MAX_ATTEMPTS=7`, schedule configurable via `RETRY_SCHEDULE`), jitter ±20%.
Success = HTTP 2xx; redirects are not followed. Each attempt is a separate row in `attempts` with `response_code`/`latency_ms`/`error`, so history is complete and DLQ references the last attempt.

Guarantee: **at-least-once**. A worker that crashes mid-delivery leaves the row `in_flight`; after `STALE_CLAIM_SEC` (120 s) the attempt is reclaimed to `pending`. Receivers deduplicate via `X-Event-Id`.

## Configuration (env)

See `.env.example`. Key variables: `DATABASE_URL`/`DB_DSN`, `API_KEY` (Bearer, empty = no auth), `RETRY_SCHEDULE`, `MAX_ATTEMPTS`, `JITTER_PERCENT`, `MAX_PAYLOAD_BYTES` (256 KiB), `REQUEST_TIMEOUT_SEC`, `ALLOW_PRIVATE_URLS=1` (**development only**, see Security).

Worker scaling: `docker compose up -d --scale worker=3` — claims via `FOR UPDATE SKIP LOCKED` are safe across concurrent processes.

## Security

- **SSRF guard:** delivery (and registration of IP literals) to private/loopback/link-local addresses is blocked by default, including `169.254.169.254` (cloud metadata) and IPv6 ULA/link-local. `ALLOW_PRIVATE_URLS=1` is for local development only.
- **Auth:** if `API_KEY` is set, all routes except `/health` and `/` require `Authorization: Bearer …`.
- **Limits:** payload size, delivery timeout, per-endpoint `rate_limit` (delivery starts per minute).
- **Known MVP limitation:** the secret is stored in plaintext — the worker needs it for signing. In production: encrypt at-rest or use KMS. The secret is never returned by the API after creation.

## Project structure

```
public/index.php     Front controller (php -S / php-fpm)
worker.php           CLI: --once | --loop
src/App.php          Routing + handlers (+ SSE)
src/Store.php        SQL: endpoints/events/attempts/dlq, SKIP LOCKED claims
src/Worker.php       Delivery state machine (single attempt)
src/Retry.php        Backoff + jitter        src/Hmac.php   Signature v1=
src/Ssrf.php         SSRF checks             src/HttpClient.php  curl/streams
src/Metrics.php      Prometheus text format  src/Config.php, Database.php, Logger.php
migrations/001_*.sql Postgres and SQLite variants (applied by Database::migrate())
tests/               run_tests.php (unit + integration), mock_receiver.php
Dockerfile / docker-compose.yml
```

## Tests

```bash
php tests/run_tests.php
```

**Unit:** HMAC (known test vector), retry schedule and jitter bounds, SSRF block lists, auth.  
**Integration:** real `php -S` app + mock receiver + `worker --once` — delivery and signature verification, idempotency, retry→DLQ→replay→delivered, rate limit, `/metrics`, SSE.  
Inside Docker: `docker compose exec app php tests/run_tests.php` (SQLite available via `pdo_sqlite`).

## Out of scope (v2)

Multi-tenancy (API key → data isolation) and gRPC streaming are v2 items; not implemented here (auth = single shared `API_KEY`).
