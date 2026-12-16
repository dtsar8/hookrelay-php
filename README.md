# rusthook-php

> Self-hosted webhook delivery service. One PHP app + Postgres. Retries, DLQ, HMAC signatures, real-time status.

PHP-реализация того же техзадания, что и Rust-вариант: приём событий, fan-out на endpoint'ы,
асинхронная доставка воркером, retry с exponential backoff, DLQ с replay, HMAC-подпись,
идемпотентность, SSE-статус, rate limiting и Prometheus-метрики. Весь прикладной код —
**~1 600 строк PHP** и 52 строки SQL-миграций, без единого внешнего пакета (composer не нужен).

| По ТЗ (Rust) | Здесь (PHP) |
|---|---|
| `tokio` + `axum` Router | `php -S` (dev) / php-fpm + фронт-контроллер `public/index.php`, роутинг в `src/App.php` |
| `sqlx` (Postgres) | PDO (`pdo_pgsql` в проде, `pdo_sqlite` для локальной разработки/тестов) |
| `reqwest` | `src/HttpClient.php`: ext-curl, с фолбэком на streams |
| Worker pool, `FOR UPDATE SKIP LOCKED` | CLI-воркер `worker.php --loop`; на Postgres тот же `FOR UPDATE SKIP LOCKED`, на SQLite — `BEGIN IMMEDIATE`. Масштаб = несколько процессов/контейнеров |
| SSE / Prometheus | `GET /events/:id/attempts` (SSE) и `GET /metrics` из коробки |

## Быстрый старт

### Docker (Postgres + app + worker)

```bash
docker compose up --build
curl localhost:18080/health   # host port via APP_PORT (default 18080; 8080 is occupied on this machine)
```

> **This host:** Docker's data-root lives on the DATA drive
> (`/media/d888/DATA/docker-engine/ext4-mnt`, an ext4 loop image mounted by
> `media-d888-DATA-docker\x2dengine-ext4\x2dmnt.mount`; `docker.service` Requires it via
> `/etc/systemd/system/docker.service.d/10-after-docker-data-mount.conf`).
> Root `/` has ~100 MB free, so images must not go to `/var/lib/docker`.

### Локально, без Docker (SQLite)

Требуется PHP >= 8.2 и `pdo_sqlite` (или `pdo_pgsql` + `DB_DSN`/`DATABASE_URL`).

```bash
php -S localhost:18080 -t public public/index.php   # API, терминал 1
php worker.php --loop                              # доставка, терминал 2
php tests/run_tests.php                            # тесты (unit + integration)
```

> PHP built-in server — только для разработки. В проде: php-fpm/FrankenPHP за nginx,
> воркер — отдельный процесс, Postgres — обязательно.

## API

| Метод | Путь | Что делает |
|---|---|---|
| `POST` | `/endpoints` | Регистрация webhook URL + secret. `secret` возвращается **один раз** при создании (дальше везде маскируется), если не передан — сгенерируется |
| `GET` | `/endpoints`, `/endpoints/:id` | Список/один endpoint (без секрета) |
| `DELETE` | `/endpoints/:id` | Деактивация |
| `POST` | `/events` | Принять событие → fan-out по endpoint'ам → attempts в `pending` |
| `GET` | `/events`, `/events/:id` | События; одно событие — с попытками |
| `GET` | `/events/:id/attempts` | JSON-список попыток; с `Accept: text/event-stream` или `?stream=1` — SSE |
| `GET` | `/dlq?status=pending\|all` | Dead-letter queue (по умолчанию только не-replay'нутые) |
| `POST` | `/dlq/:id/replay` | Replay: **новая** Attempt-строка (`attempt_number=1`, `replay_of` → мёртвая попытка), история не трогается |
| `DELETE` | `/dlq/:id` | Purge одной записи |
| `GET` | `/metrics` | Prometheus text format |
| `GET` | `/health` | `{"ok":true,...}` |

### Примеры

```bash
# 1. Endpoint (event_types необязателен = все события; поддерживается суффикс "*")
curl -s localhost:18080/endpoints -d '{
  "url": "https://example.com/hooks/orders",
  "secret": "test-secret-123",
  "event_types": ["order.*"],
  "rate_limit": 60
}'
# -> 201 {"endpoint": {"id": "...", "secret": "test-secret-123", ...}}

# 2. Событие (идемпотентность — заголовок или поле idempotency_key / event_id)
curl -s localhost:18080/events \
  -H 'Idempotency-Key: order-42-created' \
  -d '{"type": "order.created", "payload": {"order": 42}}'
# -> 201 {"event": {...}, "attempts": [{"status": "pending", ...}], "duplicate": false}
# повтор с тем же ключом -> 200 {"duplicate": true, ...} без новых попыток

# 3. Статус в реальном времени
curl -N localhost:18080/events/<event-id>/attempts -H 'Accept: text/event-stream'

# 4. DLQ
curl -s localhost:18080/dlq
curl -s -X POST localhost:18080/dlq/<dlq-id>/replay
```

Поле `endpoint_id` в событии — точечная доставка в один endpoint; без него событие
расходится по всем активным endpoint'ам, подписанным на этот `type` (fan-out).

### Формат доставки и подпись

Тело — конверт `{"id", "type", "created_at", "data"}`. Заголовки:

```
X-Signature: v1=<hex hmac-sha256>   # по "{X-Timestamp}.{rawBody}" ключом secret
X-Timestamp: 1700000000
X-Event-Id / X-Event-Type / X-Attempt-Id / X-Attempt-Number
```

Проверка на стороне получателя (PHP):

```php
$expected = 'v1=' . hash_hmac('sha256', $_SERVER['HTTP_X_TIMESTAMP'] . '.' . file_get_contents('php://input'), $secret);
hash_equals($expected, $_SERVER['HTTP_X_SIGNATURE']);
```

## Доставка: retry, DLQ, состояние

```
pending → in_flight → delivered
                      ↘ failed → retry_scheduled (новая Attempt-строка) → in_flight → ...
                      ↘ failed → dlq (терминально, после MAX_ATTEMPTS)
```

| Попытка после failure | Задержка (по умолчанию) |
|---|---|
| 1 | 5 сек |
| 2 | 5 мин |
| 3 | 30 мин |
| 4 | 2 часа |
| 5 | 5 часов |
| 6 | 10 часов |

7 попыток суммарно (`MAX_ATTEMPTS=7`, расписание — `RETRY_SCHEDULE`), джиттер ±20%.
Успех = HTTP 2xx; редиректы не фолловятся. Каждая попытка — отдельная строка в `attempts`
с `response_code`/`latency_ms`/`error`, поэтому история полна, а DLQ ссылается на последнюю.

Гарантия — **at-least-once**: упавший посреди доставки воркер оставляет `in_flight`,
через `STALE_CLAIM_SEC` (120с) попытка возвращается в `pending`. Получатель дедупит по `X-Event-Id`.

## Конфигурация (env)

См. `.env.example`. Ключевые: `DATABASE_URL`/`DB_DSN`, `API_KEY` (Bearer, пусто = без auth),
`RETRY_SCHEDULE`, `MAX_ATTEMPTS`, `JITTER_PERCENT`, `MAX_PAYLOAD_BYTES` (256 KiB),
`REQUEST_TIMEOUT_SEC`, `ALLOW_PRIVATE_URLS=1` (**только локально**, см. ниже).

Масштаб воркеров: `docker compose up -d --scale worker=3` — клейм через
`FOR UPDATE SKIP LOCKED` безопасен между процессами.

## Безопасность

- **SSRF-guard:** доставка (и регистрация IP-литералов) на private/loopback/link-local
  адреса запрещена по умолчанию, включая `169.254.169.254` (cloud metadata) и IPv6 ULA/link-local.
  `ALLOW_PRIVATE_URLS=1` — только для локальной разработки.
- **Auth:** если задан `API_KEY`, все роуты кроме `/health` и `/` требуют `Authorization: Bearer …`.
- **Лимиты:** размер payload, таймаут доставки, per-endpoint `rate_limit` (стартов доставок/мин).
- **Известное ограничение MVP:** secret хранится открытым текстом — он нужен воркеру для подписи.
  В проде: шифрование at-rest/KMS. После создания секрет API больше не отдаёт.

## Структура

```
public/index.php     фронт-контроллер (php -S / php-fpm)
worker.php           CLI: --once | --loop
src/App.php          роутинг + хендлеры (+ SSE)
src/Store.php        SQL: endpoints/events/attempts/dlq, клеймы SKIP LOCKED
src/Worker.php       стейт-машина доставки одной попытки
src/Retry.php        backoff + jitter          src/Hmac.php  подпись v1=
src/Ssrf.php         SSRF-проверки             src/HttpClient.php  curl/streams
src/Metrics.php      Prometheus-текст          src/Config.php, Database.php, Logger.php
migrations/001_*.sql Postgres и SQLite варианты (выполняет Database::migrate())
tests/               run_tests.php (unit+integration), mock_receiver.php
Dockerfile / docker-compose.yml
```

## Тесты

```bash
php tests/run_tests.php
```

Unit: HMAC (известный вектор), расписание retry и границы джиттера, SSRF-списки, auth.
Integration: настоящие `php -S` app + mock receiver + `worker --once` — доставка и проверка
подписи, идемпотентность, retry→DLQ→replay→delivered, rate limit, `/metrics`, SSE.
В Docker тесты гоняются так: `docker compose exec app php tests/run_tests.php` (внутри есть `pdo_sqlite`).

## Что не перенесено из v2 ТЗ

Multi-tenant (API key → изоляция данных) и gRPC streaming — этап v2 исходного задания,
здесь не реализованы (auth — один общий `API_KEY`). Гистограмма латентности в метриках —
пока `sum`/`count` без бакетов.
