# TechBorrow API: Swagger UI and OpenAPI documentation

| | |
|---|---|
| Swagger UI | `http://localhost/techborrow/api/docs` (also `/api/docs/`) |
| OpenAPI spec | `http://localhost/techborrow/api/openapi.yaml` (OpenAPI **3.0.3**) |
| Files | `api/openapi.yaml`, `api/docs/index.php`, `api/.htaccess` |
| Swagger UI version | `swagger-ui-dist` **5.17.14**, pinned (jsDelivr) |

## Using it

1. Open `http://localhost/techborrow/api/docs`.
2. **Authentication → POST /auth/login → Try it out**. The example body uses the demo instructor (`demo.instructor@example.test` / `BorrowDemo#2026`, test DB only). Click **Execute**.
3. Copy `data.token` from the response.
4. Click **Authorize** (top right), paste the token **without** the word `Bearer`, click **Authorize**, then **Close**. The padlocks close.
5. Use **Try it out → Execute** on any endpoint. Swagger sends `Authorization: Bearer <token>` and shows the equivalent `curl`.
6. When finished, run **POST /auth/logout** (revokes the token) and click **Authorize → Logout**.

The **Servers** dropdown has:
- `./v1`: the same server that serves the docs (default; works on localhost and on a LAN IP);
- `http://localhost/techborrow/api/v1`;
- `http://{lanHost}/techborrow/api/v1`: enter your computer's IP;
- `http://10.0.2.2/techborrow/api/v1`: for reference (reachable only from an emulator).

Requests run against the **real database** of that environment. Swagger UI is only a client and does **not** bypass authentication: protected endpoints return 401 until you authorize. This was verified: `GET /equipment` returned 401 before Authorize and 200 after.

## What is documented

All 18 implemented operations, grouped into the 9 required sections: Authentication, Dashboard, Equipment, Categories, Borrowing Requests, Borrowed Items, Announcements, Notifications, Profile. Each operation has:
- method, URL, summary and description (including the business rules and role restrictions);
- security requirement (`bearerAuth`, or none for login and register);
- path/query parameters and JSON request-body schemas with examples;
- success response schema with a realistic TechBorrow example (projectors, Arduino kits, rooms; only `example.test` demo addresses, no real student data, fake token `tb_000…`);
- error responses with examples: 400, 401 (missing / expired / revoked), 403, 404, 409, 422 (with `errors`), 500, 503.

Shared parts live in `components` (`schemas`, `responses`, `parameters`, `securitySchemes.bearerAuth`).

## Keeping the spec in sync

The route table in `api/v1/index.php` and `paths` in `api/openapi.yaml` must match. When you add or change an endpoint:
1. Add the route in `api/v1/index.php` and the handler in `api/v1/<area>.php`.
2. Add or update the path in `api/openapi.yaml` (tag, security, parameters, request body, every status code the handler can return).
3. Reload `/api/docs`. Swagger shows parse errors at the top if the YAML is invalid.
4. Optionally lint with any OpenAPI 3.0 validator (for example `npx @redocly/cli lint api/openapi.yaml`).

At delivery, all 18 routes matched the 18 documented operations, every `$ref` resolved, and Swagger UI loaded the spec with no errors.

## Security policy

| Item | Policy |
|---|---|
| Access in development | Allowed when both the host and the client IP are local/private (XAMPP, LAN, emulator). |
| Access in production | `/api/docs` returns **404** unless `api/config/api.local.php` sets `'docs' => ['enabled_in_production' => true]`. It can also be limited with `'allowed_ips' => ['203.0.113.10']`. |
| Credentials | No database credentials, secrets or real tokens in the spec or the page. The example token is all zeros. |
| Private data | Examples use fictional `example.test` users and sample equipment only. Student numbers are never shown in examples. |
| Token persistence | `persistAuthorization: false`. The token is not saved in browser storage and is gone after a reload. |
| Page hardening | Content-Security-Policy with a per-request nonce, `X-Frame-Options: DENY`, `noindex`, `Referrer-Policy: no-referrer`. |
| Dependency | Pinned `swagger-ui-dist@5.17.14` from jsDelivr. To avoid the CDN, place `swagger-ui.css` and `swagger-ui-bundle.js` from that exact release in `api/docs/vendor/`. The page then uses them automatically and the CSP drops the CDN. |
| openapi.yaml | A static public file with no secrets. To hide it in production, add `<Files "openapi.yaml"> Require ip … </Files>` to `api/.htaccess`. |
