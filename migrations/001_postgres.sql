-- rusthook (PHP port) — initial schema, Postgres dialect.
-- TEXT/ISO-8601 timestamps are deliberate: the same PHP code runs on SQLite
-- for dev/tests and Postgres in production, and lexicographic order of
-- 'YYYY-MM-DDTHH:MM:SSZ' strings equals chronological order.
CREATE TABLE IF NOT EXISTS endpoints (
    id          TEXT PRIMARY KEY,
    url         TEXT NOT NULL,
    secret      TEXT NOT NULL,
    event_types JSONB,
    active      INTEGER NOT NULL DEFAULT 1,
    rate_limit  INTEGER,
    created_at  TEXT NOT NULL,
    updated_at  TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS events (
    id              TEXT PRIMARY KEY,
    idempotency_key TEXT UNIQUE,
    type            TEXT NOT NULL,
    payload         JSONB NOT NULL,
    endpoint_id     TEXT,
    created_at      TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS attempts (
    id                TEXT PRIMARY KEY,
    event_id          TEXT NOT NULL REFERENCES events(id),
    endpoint_id       TEXT NOT NULL REFERENCES endpoints(id),
    attempt_number    INTEGER NOT NULL DEFAULT 1,
    parent_attempt_id TEXT,
    replay_of         TEXT,
    status            TEXT NOT NULL DEFAULT 'pending',
    response_code     INTEGER,
    latency_ms        INTEGER,
    error             TEXT,
    next_attempt_at   TEXT,
    claimed_at        TEXT,
    attempted_at      TEXT,
    created_at        TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_attempts_due ON attempts(status, next_attempt_at);
CREATE INDEX IF NOT EXISTS idx_attempts_event ON attempts(event_id, created_at);
CREATE INDEX IF NOT EXISTS idx_attempts_endpoint_claimed ON attempts(endpoint_id, claimed_at);
CREATE TABLE IF NOT EXISTS dlq (
    id          TEXT PRIMARY KEY,
    attempt_id  TEXT NOT NULL UNIQUE REFERENCES attempts(id),
    event_id    TEXT NOT NULL,
    endpoint_id TEXT NOT NULL,
    reason      TEXT NOT NULL,
    replayed_at TEXT,
    created_at  TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_dlq_pending ON dlq(replayed_at, created_at);
CREATE INDEX IF NOT EXISTS idx_events_type ON events(type, created_at);
