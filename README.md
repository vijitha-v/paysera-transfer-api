# Paysera Transfer API

A small, focused HTTP API for transferring funds between accounts, built with Symfony 7.4 on PHP 8.3, MySQL 8, and Redis 7. The goal of this submission is a narrow, production-quality vertical slice rather than a broad payment system: a correct, concurrent-safe, idempotent transfer endpoint with integration tests that prove it.

---

## Quickstart

Everything runs in Docker. No PHP or Composer needed on the host.

```bash
# Bring the stack up (php-fpm, nginx, mysql 8, redis 7)
docker compose up -d

# Run database migrations in dev and test databases
docker compose exec php php bin/console doctrine:migrations:migrate --no-interaction
docker compose exec -e APP_ENV=test -e APP_DEBUG=0 php php bin/console doctrine:migrations:migrate --no-interaction --env=test

# Run the test suite (7 integration tests, ~2 seconds)
make test
```

API is now live at `http://localhost:8080`.

For convenience, a `Makefile` wraps the common commands:

```bash
make up              # docker compose up -d
make down            # docker compose down
make test            # run the test suite
make migrate         # run migrations against the dev db
make migrate-test    # run migrations against the test db
make cache-clear     # clear dev + test caches
```

---

## API

Three endpoints. All responses are JSON. Errors follow RFC 7807 (`application/problem+json`).

### Create an account

```bash
curl -X POST http://localhost:8080/api/accounts \
  -H "Content-Type: application/json" \
  -d '{"ownerName": "Alice", "currency": "USD", "initialBalanceMinor": "10000"}'
```

```json
{
  "id": "019daaaf-3788-7ee4-abea-7fde0b4b1f70",
  "owner_name": "Alice",
  "balance_minor": "10000",
  "currency": "USD",
  "version": 1,
  "created_at": "2026-04-20T11:38:22+00:00"
}
```

Balances are stored as integer **minor units** (cents for USD, paise for INR, etc.) — never floats. Amounts are strings in JSON to avoid any language-level 53-bit float imprecision on large numbers.

### Get an account

```bash
curl http://localhost:8080/api/accounts/{id}
```

### Transfer funds

```bash
curl -X POST http://localhost:8080/api/transfers \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: unique-client-supplied-key" \
  -d '{
    "sourceAccountId": "019daaaf-...",
    "destinationAccountId": "019daac6-...",
    "amountMinor": "3000",
    "currency": "USD"
  }'
```

Returns `201 Created` with the persisted transfer record.

### Error shape (RFC 7807)

Every `/api` error has the same shape:

```json
{
  "type": "about:blank",
  "title": "Unprocessable Entity",
  "status": 422,
  "detail": "Insufficient funds on account ...: available 7000 USD, requested 999999 USD."
}
```

Specific cases:

| Situation                           | Status | Title                 |
|-------------------------------------|--------|-----------------------|
| Invalid JSON body / validation fail | 400    | Validation Failed     |
| Missing `Idempotency-Key` header    | 400    | Bad Request           |
| Unknown account id                  | 404    | Account Not Found     |
| Insufficient funds / currency mismatch / self-transfer | 422 | Unprocessable Entity |
| Rate-limit exceeded (10/min/source) | 429    | Too Many Requests     |

---

## Architecture decisions

The details that matter for this domain, in order of importance.

### 1. Pessimistic row locking over optimistic

`SELECT ... FOR UPDATE` (via Doctrine's `LockMode::PESSIMISTIC_WRITE`) is used inside the transfer transaction to lock both account rows before any balance mutation. For money transfers, correctness matters more than throughput: we'd rather have a thread wait than do retry-loops with potential head-of-line blocking.

The `version` column on `Account` adds **optimistic locking as defence in depth**. Doctrine auto-increments it on every `UPDATE` and adds `AND version = :old` to the WHERE clause. If something ever bypasses the pessimistic lock, a version mismatch still prevents a lost update. Two locks are better than one for financial data.

### 2. Deadlock prevention by sorted lock order

A naïve implementation where transfer A→B locks source-then-destination, while a concurrent B→A does the same, deadlocks in a cycle-of-waits. MySQL kills one with error 1213 — not good under load.

The fix: in `AccountRepository::findForUpdate`, **sort the IDs lexicographically before issuing the locking `SELECT`**. Both A→B and B→A therefore acquire locks in the same order (lower ID first). One waits, the other proceeds. No deadlock possible.

This invariant is tested by `ConcurrentTransferTest`, which spawns 8 worker processes forking in both directions.

### 3. Idempotency via a unique DB constraint

The `transfers` table has a `UNIQUE INDEX` on `idempotency_key`. The transfer service:

1. Fast-path: looks up any existing transfer with the key — returns it if found.
2. Otherwise begins a transaction, does the work, `INSERT`s the transfer row.
3. If a concurrent request with the same key won the insert first, our INSERT fails with `UniqueConstraintViolationException`. We catch it, re-query the existing row, return it.

This is the approach Stripe, Square, and most payment APIs use. It's **durable** (survives a Redis flush, unlike a pure cache-based idempotency), **atomic with the transfer itself** (the row that gates idempotency is the same row that records the transfer), and **simple**.

### 4. Money stored as integer minor units

`balance_minor` is `BIGINT` storing the amount in the smallest indivisible unit (cents for USD, paise for INR). Arithmetic uses PHP's `bcmath` to avoid any possibility of 32-bit integer overflow.

Floats are never used for money anywhere in this codebase. IEEE 754 cannot represent `0.1` exactly; over thousands of operations, you lose cents. This is a solved problem in the industry and the solution is integer minor units.

### 5. Redis for rate limiting

Symfony's sliding-window rate limiter is backed by a Redis cache pool (`config/packages/rate_limiter.yaml`). The limit is 10 transfers / minute / source-account. This bounds DB load even under a buggy client or compromised API key.

**Why Redis over MySQL for this specific job:** rate-limit checks should be sub-millisecond and must not contend with the transactional DB. Redis gives atomic INCR-with-TTL across multiple PHP instances for free.

### 6. RFC 7807 error responses via a single listener

`src/EventListener/ApiExceptionListener.php` is the only place in the codebase that maps exceptions to HTTP codes. Controllers throw; the listener translates. This keeps the controller thin and gives every `/api` endpoint a consistent error shape (`application/problem+json`) without repeated try/catch.

### 7. Structured logging with named channels

Monolog's `transfer`, `security`, and `idempotency` channels separate business events from framework noise. In production, logs go to `stderr` as JSON (so any aggregator — Loki, Datadog, CloudWatch — can index fields natively). See `config/packages/monolog.yaml`.

Every completed transfer emits a `transfer.INFO` entry with the transfer id, source, destination, amount, and currency. Every failed transfer emits a `transfer.WARNING` with the reason. Every API 4xx/5xx is logged by the exception listener.

### 8. Domain layering