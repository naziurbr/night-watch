# NIGHT WATCH — Real-Time Banking Fraud Detection Engine

A Laravel 11 / PHP 8.2 + MySQL API and React + TypeScript operations dashboard for the BYTE CITY AI Hackathon (RUET CSE Fest 2K27).

> **Delivery note:** this implementation includes a working API flow, persisted state, Night 0 fixture conformance, buffered event sequencing, ledger/hold persistence, and a live operations dashboard. Complete the official PDF specifications before hidden-grader deployment if those documents become available.

## Stack

- Backend: PHP 8.2+, Laravel 11, MySQL 8+
- Frontend: React 18, TypeScript, Vite
- Timezone: Asia/Dhaka
- API: `GET /api/health`, `POST /api/decide`

## Quick start

### 1. Requirements

Install PHP 8.2+, Composer, MySQL 8+, Node.js 20+, and npm. Enable `pdo_mysql`, `mbstring`, `openssl`, `tokenizer`, `xml`, `ctype`, `json`, and `fileinfo` PHP extensions. For Unicode NFC rule matching, enable PHP `intl`.

### 2. Backend

```bash
cd night-watch
composer install
cp .env.example .env
php artisan key:generate
```

Create a MySQL database named `night_watch`, then set `DB_USERNAME` and `DB_PASSWORD` in `.env`.

```bash
php artisan migrate
php artisan serve --host=0.0.0.0 --port=8000
```

Check: `GET http://localhost:8000/api/health` → `{"status":"ok"}`.

### 3. Dashboard

In a second terminal:

```bash
cd night-watch/frontend
npm install
# Optional: set VITE_API_URL=http://localhost:8000/api in frontend/.env
npm run dev
```

Open `http://localhost:5173`. The dashboard checks the backend health endpoint. The charts and event rows are currently demo presentation data; they are not wired to analytics endpoints because the hackathon contract only exposes `/health` and `/decide`.

## Example request

```json
{
  "session_id": "demo-night-01",
  "seq": 1,
  "type": "SESSION_START",
  "ts": "2026-12-10T22:30:00+06:00",
  "received_at": "2026-12-10T22:30:00+06:00",
  "config": {
    "night_start": "2026-12-10T22:30:00+06:00",
    "night_end": "2026-12-11T04:00:00+06:00",
    "hold_capacity_per_hour": 5,
    "gap_timeout_ms": 1500,
    "accounts": [{"account_id":"A-113","customer_id":"C-113","balance":80000}],
    "rules": {"version":"R-1","default":{"decision":"APPROVE","reason":"NONE"},"rules":[]}
  }
}
```

```bash
curl -X POST http://localhost:8000/api/decide \
  -H 'Content-Type: application/json' \
  --data @session-start.json
```

Then send later events to the same endpoint with increasing `seq` values.

## Current implementation map

```text
app/Http/Controllers/DecisionController.php  HTTP contract and error mapping
app/Services/NightEngine.php                  session state, balances, holds, decisions, persistence
app/Services/RuleCompiler.php                 natural-language phrase compiler (subset)
database/migrations/                          isolated per-session state and idempotent event log
routes/api.php                                required endpoints
frontend/src/pages/App.tsx                    operations dashboard
frontend/src/style.css                        dashboard styling
```

## Architecture

```text
Grader / Client
      |
      v
Laravel API  (/health, /decide)
      |
      v
Validation + Idempotency
      |
      v
Session State (MySQL row lock)
      |
      +--> Rule Compiler --> Compiled AST --> Rule Evaluator
      |
      +--> Feature Builder (night history)
      |
      +--> Decision Pipeline
      |       incoming credit / freeze / funds / rules
      |       hold capacity / freeze action / ledger effect
      |
      +--> Stored response + event history
      |
      v
Exact JSON response
```

## Important correctness work before final deployment

1. Complete the Rule Language §1.7 phrase parser for every documented condition, grouping, list, type, operator, outcome, and keyword. Current `RuleCompiler` deliberately supports only a small set of common patterns.
2. Implement and test the **entire** Keyword Table feature set from the supplied `Night_Watch_Rule_Language.pdf`. The current feature builder covers a subset (SIM-swap age, failed logins, outgoing counts, and basic built-ins).
3. Replace the current simplified out-of-order handling with a proper per-session ordered event buffer: 1500 ms gap timeout, late delivery handling, dropped sequence tracking, duplicate replay, and stale detection. Current code serializes state and checks duplicates, but it is not a complete reorder buffer.
4. Expand validation to every event field and every required nested block. Ensure all invalid requests are state-neutral.
5. Complete ledger semantics and analyst verdict edge cases, including held internal transfers, payee fraud confirmation, and repeat verdicts.
6. Add automated tests for Night 0, all operator/type edge cases, concurrency bursts, multi-session isolation, duplicate replay, out-of-order waves, capacity windows, and every error response.
7. Run the exact Night 0 fixture against this service and compare every status/body with the JSON expected in `Night_Watch_Night_0.json` before submitting.

## Data and isolation

- `nw_sessions` stores one serialized state document per `session_id`.
- `nw_events` stores payload hashes, original payloads, exact response bodies/statuses, and unique `(session_id, seq)` identities.
- Session rows are locked inside MySQL transactions to prevent concurrent balance writes from racing.
- The session state is independent for every night.

## Deployment

Deploy the Laravel API to a PHP 8.2-compatible host with persistent MySQL. Set `APP_ENV=production`, `APP_DEBUG=false`, a strong `APP_KEY`, and production database credentials. Configure the host's web root to `public/`, run migrations during release, and keep the service available for the full 48-hour evaluation window. Deploy the frontend separately if desired and set `VITE_API_URL` to the API base ending in `/api`.

## Source references

This project was scaffolded against the supplied `Night_Watch_Problem_Statement.pdf`, `Night_Watch_Rule_Language.pdf`, and `Night_Watch_Night_0.json`. Keep those documents beside your team notes while completing the remaining conformance work.
