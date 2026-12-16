# rusthook-php

> Self-hosted webhook delivery service. One PHP app + Postgres. Retries, DLQ, HMAC signatures, real-time status.

PHP-реализация техзадания «Webhook Delivery Service»: приём событий, fan-out на
endpoint'ы, асинхронная доставка воркером, retry с exponential backoff, DLQ с replay,
HMAC-подпись, идемпотентность. Вне целевой ветки v2 (multi-tenant, gRPC) — не реализуем.

## Фичи (MVP + v1.1)

| Фича | Статус по плану |
|---|---|
| `POST /events`, `POST /endpoints` | этап 4–6 |
| Delivery worker (async) | этап 5 |
| Retry 5с → 5мин → 30мин → 2ч → 5ч → 10ч + jitter | этап 5 |
| DLQ + `GET /dlq` + `POST /dlq/:id/replay` | этап 5 (входит в воркер) / 6 (API) |
| HMAC-SHA256 `X-Signature: v1=...` + `X-Timestamp` | этап 3 (подпись) + 5 (доставка) |
| Idempotency по `event_id` / `Idempotency-Key` | этап 4 |
| SSE `GET /events/:id/attempts`, Prometheus `/metrics`, rate limit | этап 6 |
| Интеграционные тесты | этап 7 |
| Docker (один образ, compose: app+worker+Postgres) | этап 8 |

## Целевая архитектура (один процесс на роль)

```
php -S / php-fpm (public/index.php) ──▶ Store ──▶ Postgres (PDO)
php worker.php --loop ────────────────▶ Store ──▶ HTTP-получатели (curl)
GET /events/:id/attempts ── SSE ────────▶ Store
GET /metrics ───────────────────────────▶ Store (снапшот из БД)
```

Клейм попыток воркерами: `FOR UPDATE SKIP LOCKED` на Postgres.

## План этапов (коммиты)

1. **Идея** — этот README, `.gitignore`. Проверка: только документация.
2. **Каркас** — composer-метаданные, конфиг из env, PDO-слой, SQL-миграции
   (Postgres + SQLite), autoloader. Проверка: миграции применяются, таблицы созданы.
3. **Домен-утилиты** — HMAC, retry-backoff+jitter, SSRF-guard, логгер, HTTP-клиент.
   Проверка: unit-ассерты (известный HMAC-вектор, расписание, списки IP).
4. **Хранилище** — `Store`: endpoints/events/attempts, идемпотентность, клейм.
   Проверка: CRUD + dedup + claim/finish на временной SQLite.
5. **Воркер доставки** — `Worker` + `worker.php`: доставка, retry, DLQ-запись.
   Проверка: mock-receiver получает вебхук, подпись сходится, статус `delivered`.
6. **HTTP API** — `App` (все роуты incl. SSE и `/metrics`), фронт-контроллер.
   Проверка: curl-сценарий health→endpoint→event→worker→delivered, `/metrics`, SSE.
7. **Тесты** — `tests/run_tests.php` (unit + integration) + mock receiver.
   Проверка: полный прогон.
8. **Docker + финальная документация** — Dockerfile, docker-compose, полный README.

Статус: этап 1.
