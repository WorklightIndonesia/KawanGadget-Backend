# Kawan Gadget API — v1

Base URLs:

| Env | URL |
|---|---|
| Production | `https://api.kawangadget.id` |
| Staging | `https://api-staging.kawangadget.id` |
| Local | `php -S 127.0.0.1:8080 -t public public/index.php` |

Every endpoint lives under `/v1`. This API is the only source of truth for the Flutter app, the website, the CMS and the cashier dashboard and scanner.

---

## Conventions

### Success envelope
```json
{ "data": { ... }, "meta": { } }
```
`meta` is always an object. List endpoints accept `?page=` (default 1) and `?per_page=` (default 20, max 100) and return `meta.total`, `meta.page` and `meta.per_page`.

### Error envelope
```json
{
  "error": { "code": "VALIDATION_FAILED", "message": "Some fields are invalid", "fields": { "username": "Required, max 64 characters" } },
  "request_id": "9f1c…"
}
```
`fields` is always an object, and it is empty `{}` when the error does not concern a specific field. Clients should branch on `error.code`, not on `message`.

### Request ID
Every response carries an `X-Request-Id` header. If the client sends `X-Request-Id` and it matches `[A-Za-z0-9-]{8,64}`, the server echoes it back; otherwise the server generates one. The same id appears in server logs and in `audit_log`. Include it in bug reports.

### Authentication
`Authorization: Bearer <token>`. The token is 64 hex chars (32 random bytes). There are no JWTs and no refresh tokens. The server stores only the SHA-256 of the token.

| Principal | Login | Session lifetime |
|---|---|---|
| Staff (`admin`, `kasir`) | `POST /v1/staff/login` (username + password) | 12 h fixed |
| Member | `POST /v1/auth/login` (phone + 6-digit PIN) — *Fase 1* | Sliding 90 days since last use, hard cap 1 year |

Role requirements are enforced server-side on every route. `kasir` routes accept `kasir` and `admin`.

### Data types
- Money: integer rupiah, e.g. `5799000`.
- Points: integer.
- Timestamps: UTC ISO-8601, always `YYYY-MM-DDTHH:MM:SSZ` (e.g. `2026-12-14T10:00:00Z`). Parse as UTC; convert to WIB on the client.
- Phone numbers: normalized to `62…`.

### Caching (public content, Fase 2)
Public content endpoints send `ETag: "v{version}"` and `Cache-Control: public, max-age=30`. When the client sends a matching `If-None-Match`, the server returns `304 Not Modified`.

### CORS
Only `https://kawangadget.id` and `https://www.kawangadget.id` are allowed. On the dev env, origins listed in `config.php`'s `cors_dev_origins` are also allowed. Native apps (Flutter) are not affected by CORS.

---

## Error codes

| HTTP | code | Meaning |
|---|---|---|
| 400 | `INVALID_JSON` | Body is not a valid JSON object |
| 401 | `UNAUTHENTICATED` | Missing, invalid or expired token |
| 401 | `INVALID_CREDENTIALS` | Wrong username/password (staff) or phone/PIN (member) |
| 403 | `FORBIDDEN` | Authenticated but role not allowed |
| 404 | `NOT_FOUND` | Route or resource not found |
| 405 | `METHOD_NOT_ALLOWED` | Route exists, method does not |
| 413 | `PAYLOAD_TOO_LARGE` | Body over the limit (1 MB JSON, 5 MB media) |
| 422 | `VALIDATION_FAILED` | See `error.fields` |
| 429 | `RATE_LIMITED` | Too many attempts; retry later |
| 500 | `INTERNAL_ERROR` | Unexpected server error (details only in server log) |
| 503 | `SERVICE_UNAVAILABLE` | Dependency (database) unreachable |

Codes that later phases will add include `POINTS_INSUFFICIENT`, `ACCOUNT_LOCKED`, `OTP_INVALID`, `OTP_EXPIRED`, `MEMBER_BLOCKED` and `OUT_OF_STOCK`. Each will be documented here when its endpoint ships.

---

## Endpoints available now (Fase 0)

### `GET /v1/health`
Public. Liveness plus a database check.

**200**
```json
{ "data": { "status": "ok", "db": "ok", "time": "2026-12-14T10:00:00Z" }, "meta": {} }
```
**503** `SERVICE_UNAVAILABLE` when the database is unreachable.

### `POST /v1/staff/login`
Public.

**Request**
```json
{ "username": "kasir", "password": "••••••" }
```
The username is case-insensitive.

**200**
```json
{
  "data": {
    "token": "64-hex-chars",
    "expires_at": "2026-12-14T22:00:00Z",
    "staff": { "id": 2, "username": "kasir", "name": "Kasir Dev", "role": "kasir" }
  },
  "meta": {}
}
```

**Errors**
- `422 VALIDATION_FAILED`
- `401 INVALID_CREDENTIALS`: the same response for an unknown user, a wrong password or a disabled account.
- `429 RATE_LIMITED`: after 5 failed attempts for a username within 15 minutes. A successful login resets the counter.

### `POST /v1/staff/logout`
Requires a staff token (any role). Deletes the current session.

**200** `{ "data": { "logged_out": true }, "meta": {} }`

**401** `UNAUTHENTICATED`

---

## Planned endpoints

Contracts are finalized in the listed phase. Role legend: — = public, M = member, K = kasir or admin, A = admin.

| Method | Path | Role | Phase |
|---|---|---|---|
| GET | `/v1/home` | — | 2 |
| GET | `/v1/products`, `/v1/products/{slug}` | — | 2 |
| GET | `/v1/brands`, `/v1/categories` | — | 2 |
| GET | `/v1/tips`, `/v1/tips/{id}` | — | 2 |
| GET | `/v1/site`, `/v1/app/config` | — | 2 |
| POST | `/v1/auth/otp`, `/v1/auth/register`, `/v1/auth/login`, `/v1/auth/reset-pin` | — | 1 |
| POST | `/v1/auth/logout` | M | 1 |
| GET, PATCH | `/v1/me` | M | 1 |
| POST | `/v1/me/pin`, `/v1/me/barcode/rotate` | M | 1 |
| GET | `/v1/me/points`, `/v1/me/redemptions`, `/v1/me/devices` | M | 1 |
| GET, PUT, DELETE | `/v1/me/favorites/{product_id}` | M | 1 |
| GET | `/v1/rewards` | M | 1 |
| DELETE | `/v1/me` | M | 1 |
| GET | `/v1/cashier/members` | K | 1 |
| POST | `/v1/cashier/redemptions` (header `Idempotency-Key`) | K | 1 |
| POST | `/v1/cashier/purchases` | K | 1 |
| GET | `/v1/cashier/purchases/unmatched` | K | 1 |
| POST | `/v1/cashier/purchases/{id}/member` | K | 1 |
| GET | `/v1/admin/members`, `/v1/admin/members/{id}` | A | 1 |
| PATCH | `/v1/admin/members/{id}` | A | 1 |
| POST | `/v1/admin/members/{id}/adjustments`, `/v1/admin/members/{id}/devices` | A | 1 |
| GET, POST | `/v1/admin/point-rules` | A | 1 |
| GET, POST, PATCH | `/v1/admin/staff` | A | 1 |
| GET | `/v1/admin/audit-log` | A | 1 |
| GET, POST, PATCH | `/v1/admin/products[/{id}]`, `.../variants`, `.../media` | A | 2 |
| POST | `/v1/admin/products/import` (`?dry_run=1`), `/v1/admin/media` | A | 2 |
| GET, POST, PATCH | `/v1/admin/banners`, `collections`, `tips`, `rewards`, `brands`, `categories` | A | 2 |
| GET, PUT | `/v1/admin/site-content`, `/v1/admin/settings` | A | 2 |
| GET | `/v1/admin/preview/{home\|catalog\|site}` | A | 2 |
| POST | `/v1/admin/publish`, `/v1/admin/publish/rollback` | A | 2 |
| GET | `/v1/admin/sync` | A | 3 |

---

## Operations

```bash
cp config.example.php config.php      # fill in db credentials and env
php scripts/migrate.php               # applies migrations/*.sql not yet in schema_migrations
php scripts/seed_dev.php              # dev/staging only; prints staff passwords once
php scripts/seed_dev.php --reset-passwords
BASE_URL=http://127.0.0.1:8080 SMOKE_ADMIN_PASS=... php tests/smoke.php
```
Logs are written to `logs/app-YYYY-MM-DD.log` as JSON lines. Before writing, the logger redacts tokens, OTPs, PINs and passwords, and masks phone numbers.
