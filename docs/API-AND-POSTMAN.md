# TechBorrow HTTP endpoints and Postman guide

TechBorrow has two HTTP interfaces that share one database and one set of business rules:

| Interface | Base URL (XAMPP) | Format | Auth | Used by |
|---|---|---|---|---|
| **Mobile REST API v1** (new) | `http://localhost/techborrow/api/v1` | JSON | Bearer token | Android app, Swagger UI, Postman |
| Web form handlers (original) | `http://localhost/techborrow` | HTML + redirects | PHP session cookie | Browser web app |

The REST API is an **additional** layer: no existing page, form handler, table or business rule was changed.
Interactive documentation: **`http://localhost/techborrow/api/docs`** (Swagger UI, see `SWAGGER-DOCUMENTATION.md`).
Android/LAN setup: `MOBILE-API-SETUP.md`.

---

## Part 1 — Mobile REST API v1

### Architecture

```text
Android app / Swagger UI / Postman
        │  HTTPS or HTTP + "Authorization: Bearer tb_…"
        ▼
api/.htaccess  (mod_rewrite: /api/v1/* → api/v1/index.php, /api/docs → api/docs/index.php)
        ▼
api/v1/index.php  ── front controller + route table (keep in sync with api/openapi.yaml)
   ├─ api/bootstrap.php        stateless setup (no session cookie), loads helpers below
   ├─ api/middleware/cors.php  CORS allow-list + OPTIONS preflight
   ├─ api/middleware/auth.php  token issue / validate / revoke, role checks
   ├─ api/helpers/*.php        JSON envelope, request parsing, config, DB, serializers
   └─ api/v1/{auth,dashboard,equipment,requests,borrowed,announcements,notifications,profile}.php
        ▼
Existing code reused:  config/database.php → getDbConnection()
                       includes/functions.php → getEffectiveEquipmentAvailability(), getDashboardStats(), getRoleLabel()
        ▼
MySQL techborrow_db  (+ new table api_tokens)
```

### Response format

```json
{ "success": true,  "message": "Equipment retrieved successfully.", "data": { } }
{ "success": false, "message": "Authentication token is missing. Send \"Authorization: Bearer <token>\".", "data": null }
```
HTTP 422 responses also include `"errors": { "field": "message" }`.

Status codes: `200` OK · `201` created · `204` CORS preflight · `400` malformed JSON · `401` missing/invalid/expired/revoked token or bad login · `403` role not allowed · `404` not found **or not yours** · `405` wrong method · `409` conflict (duplicate email, equipment unavailable) · `413` body > 1 MB · `422` validation · `500` server error (details only in the PHP error log) · `503` database unavailable.

### Authentication

1. `POST /auth/login` `{ "email", "password", "device_name"? }` → `data.token`, `expires_at`, `expires_in`, `user`.
2. Send `Authorization: Bearer <token>` on every other call.
3. `POST /auth/logout` revokes the token.

Security design:
- Token = `tb_` + 64 hex characters from `random_bytes(32)` (256 bits).
- Only `SHA-256(token)` is stored (`api_tokens.token_hash`); the plain token is shown once and never stored or logged.
- Default lifetime 7 days (`api/config/api.php` → `token_ttl_hours`); at most 10 active tokens per user (oldest revoked).
- Every request re-checks that the account is still `active` (same rule as `currentUser()`).
- Changing the password through `PUT /profile` revokes the user's other tokens.
- Login uses the same rules and message as `index.php`; unknown emails take the same time as wrong passwords.
- Browser sessions of the web app are untouched (the API never starts or reads a session cookie).

### Endpoints

| Method | Path | Roles | Notes |
|---|---|---|---|
| POST | `/auth/login` | public | Active accounts only |
| POST | `/auth/register` | public | Same as `register.php`: creates an active **instructor**; password ≥ 6 |
| POST | `/auth/logout` | any | Revokes current token |
| GET | `/auth/me` | any | Current user (no password hash) |
| GET | `/dashboard` | instructor, admin | Instructor: own counts + recent requests/notifications/announcements. Admin: `getDashboardStats()`. Student: 403 |
| GET | `/equipment` | any | Non-archived, ordered by name. `?search=` (name/code/category), `?category_id=`, `?requestable_only=1` |
| GET | `/equipment/{id}` | any | Adds `availability` from `getEffectiveEquipmentAvailability()`; optional `?start_datetime=&due_datetime=` |
| GET | `/categories` | any | With `equipment_count` (non-archived) |
| GET | `/requests` | instructor | Own requests with items; `?status=` |
| POST | `/requests` | instructor | Same rules as `actions/submit-request.php` (see below) |
| GET | `/requests/{id}` | instructor | Own request + items + latest review; others' → 404 |
| GET | `/my-borrowed-items` | instructor | Own items still out (`borrowed`/`overdue`) |
| GET | `/return-history` | instructor | Own items with a recorded return |
| GET | `/announcements` | any | Newest first; `?limit=` (≤ 100) |
| GET | `/notifications` | any | Own; `{ unread_count, notifications[] }`; `?unread_only=1`, `?limit=` (≤ 200) |
| POST | `/notifications/{id}/read` | any | Own only; others' → 404 |
| GET | `/profile` | any | Same as `/auth/me` |
| PUT | `/profile` | any | Same rules as `actions/update-profile.php`; JSON or form-encoded body |

#### Submit a borrowing request

```http
POST /techborrow/api/v1/requests
Authorization: Bearer <token>
Content-Type: application/json

{
  "purpose": "Robotics laboratory exercise",
  "location_room": "Room 304 - Engineering Building",
  "start_datetime": "2026-12-08T08:00",
  "due_datetime": "2026-12-08T12:00",
  "items": [ { "equipment_id": 5, "quantity": 4 }, { "equipment_id": 1, "quantity": 1 } ]
}
```
Rules (identical to the web form): all fields required; start before due; repeated `equipment_id`s are merged by adding quantities; each item must be available for the whole period (`409` otherwise); the request is created as `pending` with `quantity_approved = 0`, and the "Borrowing request submitted" notification is written in the same transaction. Only valid JSON item entries are accepted (the web form silently skips malformed rows; the API reports them as 422).

`location_room` is stored in `borrowing_requests.activity_name` (labelled "Location / Room" in the web app).

### Business-rule decisions and conflicts

| Requirement in the brief | Existing rule | Decision |
|---|---|---|
| `POST /requests/{id}/cancel` | No cancel workflow exists (status `cancelled` is never set by any code) | **Not implemented** (returns 404). Adding it would be a new business rule. |
| Students submitting requests | Students use the public form with a mandatory portrait photo and consent; they do not use the instructor form | Students can log in and read equipment/announcements/notifications/profile; request endpoints are **instructor-only** (403). |
| Admin workflows (review/release/return) | Admin-only web pages | Stay in the web app; the API exposes the admin dashboard only. |
| Duplicate requests | Pending requests do not reserve stock; identical requests are allowed | Preserved: a second identical request is accepted. Duplicate lines **inside** one request are merged. |
| Registration password length | `register.php`: ≥ 6; profile change: ≥ 8 | Both preserved as-is. |
| Current password on profile change | Not required by the web form | Preserved; API additionally revokes the user's other tokens after a password change. |

### Database migration

New table `api_tokens` (no existing table changed):

```bash
# phpMyAdmin → techborrow_db → Import → database/migrations/001_create_api_tokens.sql
# or
C:\xampp\mysql\bin\mysql.exe -u root techborrow_db < database\migrations\001_create_api_tokens.sql
```
Rollback: `DROP TABLE api_tokens;`

### Configuration

`api/config/api.php` (defaults, committed) + optional `api/config/api.local.php` (per machine, not committed; copy `api.local.php.example`).

- `environment`: `auto` (default) → **development** when both the Host header and the client IP are loopback/private (XAMPP, emulator `10.0.2.2`, LAN `192.168.x.x`), otherwise **production**.
  - development: the API connects to the local XAMPP DB in `local_database`; Swagger UI is on; dev CORS origins are allowed.
  - production: the API uses the existing `getDbConnection()` unchanged; Swagger UI is off unless `docs.enabled_in_production`.
- Why: `config/database.php` treats any host other than `localhost`/`127.0.0.1` as live and would send an Android device on the LAN to the **remote** database. The API handles this without changing `database.php`.
- `cors.development_origins` / `cors.production_origins`: exact origins only, no wildcard, no credentials.

### Quick test with curl (Windows: use `curl.exe`)

```bash
curl -s -X POST http://localhost/techborrow/api/v1/auth/login -H "Content-Type: application/json" -d "{\"email\":\"demo.instructor@example.test\",\"password\":\"BorrowDemo#2026\"}"
curl -s http://localhost/techborrow/api/v1/equipment -H "Authorization: Bearer <token>"
curl -s -i -X OPTIONS http://localhost/techborrow/api/v1/equipment -H "Origin: http://evil.test"      # no Access-Control-Allow-Origin
curl -s -i -X OPTIONS http://localhost/techborrow/api/v1/equipment -H "Origin: http://localhost:5173" # origin echoed back
```

### Postman

1. Import `docs/TechBorrow.postman_collection.json`.
2. Collection variables: `base_url` = `http://localhost/techborrow` (or `http://<LAN-IP>/techborrow`), `email`, `password` (an instructor account for the full run).
3. Run **Mobile REST API v1 → Authentication → Login (stores token)**; the token is saved in `{{token}}` automatically.
4. Run the folders in order (or "Run collection"). **Logout (run last)** revokes the token.
5. Every request has tests for its status code and the JSON envelope.

The second folder, **Web form workflows**, contains the original session/HTML requests unchanged (see Part 2).

### Automated end-to-end test (browser)

`docs/api-e2e-test.js` runs 102 checks, including cross-user access, role permissions, revocation, the admin web workflow and checks that the web app still works.
Use a **local/disposable** DB with `docs/demo-accounts.sql` and `docs/api-test-fixtures.sql` imported, open `http://localhost/techborrow/api/v1/`, then in the DevTools console:

```js
const t = await import('/techborrow/docs/api-e2e-test.js');
await t.run();
```

### Test results (local XAMPP, 3 Dec 2026)

Environment: Windows XAMPP (Apache + MariaDB, phpMyAdmin 5.2.1), PHP's `date.timezone` 7 h behind MySQL (see Known limitations). The DB was empty, so it was seeded with `demo-accounts.sql` + `api-test-fixtures.sql`.

| Area | Result |
|---|---|
| Browser E2E suite (`api-e2e-test.js`) | **102/102 passed** on the final code (3 full runs; earlier runs found and fixed a test-harness origin assumption and a PHP/MySQL clock mismatch) |
| Expired token (DB `expires_at` set to the past) | Passed: 401 "Authentication token has expired." |
| Postman collection v1 folder (30 requests, replayed in the browser with the collection's variables and expected statuses) | **30/30 passed** |
| Swagger UI: spec loads with 0 errors, 18 operations in 9 tags | Passed |
| Swagger UI: Try it out `POST /auth/login` | Passed (200) |
| Swagger UI: `GET /equipment` before Authorize → 401, after Authorize → 200 with `Authorization: Bearer` in the generated curl | Passed |
| OpenAPI: all `$ref`s resolve; route table ↔ spec in sync (18/18) | Passed (`check_spec` script) |
| Dev/prod detection, docs hidden in production, CORS allow/deny, no `Set-Cookie` | Passed (PHP built-in server, spoofed Host headers) |
| Android classes compile (Java 8 target) | Passed against stub Android/org.json APIs. **Not built into an APK and not run on a device** (no Android SDK available during testing). |
| Physical phone over Wi-Fi | **Not tested** (no device). The LAN path was tested only by Host-header simulation. |

The "Expired token" check is not part of `t.run()`: it needs a manual `UPDATE api_tokens SET expires_at = NOW() - INTERVAL 1 MINUTE …` between steps (see `runExpiry()` in the script).

### Known limitations

- **Timezone mismatch (existing web-app behavior):** on this XAMPP, PHP (`date.timezone`, default Europe/Berlin) runs 7 hours behind MySQL (system time). The web app mixes `date()` and `NOW()`; for example, `actions/process-return.php` rejects a return time "in the future" using PHP's clock. The API uses MySQL's clock for all comparisons. Recommendation (outside the API, not applied): set `date.timezone = Asia/Shanghai` (or your zone) in `C:\xampp\php\php.ini` and restart Apache.
- **Vercel:** `vercel.json` routes only `*.php`, and the PHP runtime only covers `api/*.php`, so `/api/v1/*` and `/api/docs` are not served on the current Vercel deployment. A route such as `{ "src": "/api/v1(/.*)?", "dest": "/api/router.php?path=api/v1/index.php" }` placed before the existing `*.php` route should work, because `api/v1/index.php` reads the original path from `REQUEST_URI`. This is an **untested suggestion**: `vercel.json` was left unchanged so the approved deployment is not affected.
- No login rate limiting (the web form has none either). Consider adding one before public exposure.
- No pagination. Lists return everything, as the web pages do (`limit` exists for announcements and notifications).
- Tokens are kept on the phone in app-private SharedPreferences. Encrypting them with the Keystore would need extra libraries.
- `cancel` is not available (see the decisions table above).

---

### Public student requests (no token)

Same flow and rules as `student-borrow.php` / `actions/submit-student-request.php`.

| Method | Path | Notes |
|---|---|---|
| GET | `/api/v1/student-requests/equipment` | Requestable equipment. Add `start_datetime` and `due_datetime` to get `available` units for that period. |
| POST | `/api/v1/student-requests` | `multipart/form-data`: `full_name`, `student_number`, `email`, `department`, `purpose`, `location_room`, `start_datetime`, `due_datetime`, `photo_consent=1`, `equipment_id[0..]`, `quantity[0..]`, `student_photo` (JPEG/PNG/WebP, max 5 MB). 201 = saved as pending; 409 = not enough units or the email/number belongs to another account; 413 = upload too large; 415 = not multipart; 422 = validation. |

Tested on local XAMPP: list with/without period, 201 submit (photo saved to `uploads/student-faces/`), repeat submission reuses the student, 409 over-quantity, 409 email/number mismatch, 422 duplicate item, 422 non-image photo, 422 missing consent, 415 JSON body.

### Admin endpoints (role admin)

Each mirrors an admin web page / form handler with the same rules, messages, notifications and audit log entries.

| Method | Path | Web equivalent |
|---|---|---|
| GET | `/api/v1/admin/equipment?sort=&direction=` | admin/equipment.php (includes archived) |
| POST | `/api/v1/admin/equipment` | manage-equipment.php create (JSON, or multipart with `photo`) |
| POST | `/api/v1/admin/equipment/{id}` | manage-equipment.php update (POST so a photo can be uploaded; `remove_photo=1`) |
| DELETE | `/api/v1/admin/equipment/{id}` | manage-equipment.php delete (archives when history exists) |
| POST | `/api/v1/admin/categories` | manage-category.php |
| GET | `/api/v1/admin/requests?status=` | admin/requests.php (`approved` = release list) |
| GET | `/api/v1/admin/requests/{id}` | admin/request-details.php (+ availability per item) |
| GET | `/api/v1/admin/requests/{id}/photo` | admin/student-photo.php (image bytes) |
| POST | `/api/v1/admin/requests/{id}/review` | review-request.php (`decision`: approve/reject, `reason`) |
| POST | `/api/v1/admin/requests/{id}/release` | release-item.php |
| GET | `/api/v1/admin/returns` | admin/returns.php (`server_now` + `transactions`) |
| POST | `/api/v1/admin/returns/{transaction_id}` | process-return.php (`condition`, `return_datetime`, `remarks`) |
| GET/POST | `/api/v1/admin/maintenance` | admin/maintenance.php, manage-maintenance.php create; report filters `status`, `from`, `to` |
| PUT | `/api/v1/admin/maintenance/{id}` | manage-maintenance.php update |
| GET | `/api/v1/admin/users` | admin/users.php |
| PUT | `/api/v1/admin/users/{id}/status` | update-user-status.php (also revokes that user's app tokens when not active) |
| GET | `/api/v1/admin/reports?period=weekly\|monthly` | admin/reports.php |
| POST/PUT/DELETE | `/api/v1/admin/announcements[/{id}]` | create-announcement.php |

Tested on local MySQL (66 checks) and on SQLite with the PHP built-in server (34 checks): role blocks (401/403), every validation error, approve/reject/release/return state rules, stock changes, archive vs delete, notifications, token revocation on deactivation, reports and announcements. Static SQLite query check: 228/228.

## Part 2 — Web form handlers (original, unchanged)

The app uses `/techborrow` on local XAMPP and the domain root on the configured public host. These are PHP page/form routes, not JSON REST endpoints. Successful form posts typically return a redirect (302) to a page that renders a flash message. PHP session cookies are used for authenticated pages: use the same Postman cookie jar and sign in before protected requests. Role checks redirect unauthorized users rather than returning a JSON 401/403.

| Method | Path | Access | Purpose / important fields |
|---|---|---|---|
| GET | `/index.php` | Public | Sign-in form |
| POST | `/index.php` | Public | Sign in: `email`, `password`; active account required |
| POST | `/register.php` | Public | Register instructor account |
| GET | `/student-borrow.php` | Public | Public student equipment request form |
| POST | `/actions/submit-student-request.php` | Public | Student request multipart form: `full_name`, `student_number`, `email`, `department`, `purpose`, `location_room`, `start_datetime`, `due_datetime`, `equipment_id[]`, `quantity[]`, `photo_consent=1`, and `student_photo` file |
| POST | `/actions/submit-request.php` | Instructor | `purpose`, `location_room`, `start_datetime`, `due_datetime`, `equipment_id[]`, `quantity[]` |
| POST | `/actions/review-request.php` | Admin | `request_id`, `decision=approve\|reject`, optional `reason` |
| POST | `/actions/release-item.php` | Admin | `request_id` |
| POST | `/actions/process-return.php` | Admin | `transaction_id`, `return_datetime`, `condition=good\|damaged\|incomplete\|maintenance`, optional `remarks` |
| POST | `/actions/manage-equipment.php` | Admin | Create/update/delete equipment |
| POST | `/actions/manage-category.php` | Admin | `name`, optional `description` |
| POST | `/actions/manage-maintenance.php` | Admin | `action`, `equipment_id`, `issue_description`, `status`, optional `maintenance_id`, `assigned_to` |
| POST | `/actions/create-announcement.php` | Admin | `action`, `title`, `message`, `announcement_id` as applicable |
| POST | `/actions/update-user-status.php` | Admin | `user_id`, `account_status=active\|inactive\|suspended` |
| POST | `/actions/mark-notification-read.php` | Signed-in user | `notification_id` |
| POST | `/actions/update-profile.php` | Signed-in user | `full_name`, `email`, `department`, optional `new_password`, `confirm_password` |

The sample requests change data. Use a disposable test database.
