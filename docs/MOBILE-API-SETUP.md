# TechBorrow mobile API: setup for local development and Android

This guide connects the Android app (or any phone or emulator) to the TechBorrow PHP backend running in XAMPP on your computer.
For the endpoint reference, see `API-AND-POSTMAN.md`. For interactive docs, see `SWAGGER-DOCUMENTATION.md`.

## 1. Server setup (once)

1. Start **Apache** and **MySQL** in the XAMPP Control Panel.
2. Make sure the project is at `C:\xampp\htdocs\techborrow` and the web app works at `http://localhost/techborrow/`.
3. Import the token migration into `techborrow_db`:
   - phpMyAdmin → `techborrow_db` → **Import** → `database/migrations/001_create_api_tokens.sql`, or
   - `C:\xampp\mysql\bin\mysql.exe -u root techborrow_db < database\migrations\001_create_api_tokens.sql`
4. (Test DB only) import `docs/demo-accounts.sql` and `docs/api-test-fixtures.sql` for sample logins and equipment.
5. Check `http://localhost/techborrow/api/v1/`. It should return `{"success":true,"message":"TechBorrow API v1 is running.",...}`.

`mod_rewrite` and `AllowOverride All` are enabled by default in XAMPP. If `/api/v1/...` returns an Apache 404, enable `LoadModule rewrite_module` in `C:\xampp\apache\conf\httpd.conf`. As a fallback, every endpoint also works as `/api/v1/index.php/<path>`, for example `/api/v1/index.php/equipment`.

## 2. Which base URL to use

| Client | Base URL | Why |
|---|---|---|
| Browser / Postman on the computer | `http://localhost/techborrow/api/v1/` | Same machine |
| **Android emulator** (Android Studio AVD) | `http://10.0.2.2/techborrow/api/v1/` | `10.0.2.2` is the emulator's alias for the host computer. `localhost` inside the emulator is the emulator itself. |
| **Physical phone** on the same Wi-Fi | `http://<computer-LAN-IP>/techborrow/api/v1/`, e.g. `http://192.168.1.10/techborrow/api/v1/` | The phone reaches the computer over the local network |
| Phone over USB with port forwarding (optional) | `http://localhost/techborrow/api/v1/` after `adb reverse tcp:80 tcp:80` | Forwards the phone's port 80 to the computer |
| Production | `https://<your-domain>/api/v1/` | HTTPS required |

**Never hard-code `localhost` for a real device.** On the phone, `localhost` means the phone.

### Find the computer's LAN IP (Windows)

```powershell
ipconfig
# "Wireless LAN adapter Wi-Fi" → IPv4 Address . . . : 192.168.1.10
```

### Let the phone reach Apache

1. Phone and computer must be on the **same Wi-Fi** (not a guest network with client isolation).
2. Windows Firewall must allow inbound TCP 80 for Apache (`httpd.exe`). Windows asks the first time Apache starts. If you clicked Cancel: *Windows Defender Firewall → Allow an app → Apache HTTP Server → Private ✔*.
3. XAMPP listens on all interfaces by default (`Listen 80` in `httpd.conf`).
4. Test from the phone's browser: `http://192.168.1.10/techborrow/api/v1/` should show the JSON "running" message.

### Database selection on the LAN (important)

`config/database.php` treats every host other than `localhost`/`127.0.0.1` as the **live** server, so a phone using `192.168.1.10` would make the web app connect to the remote database. The API avoids this. When both the requested host and the client IP are private or loopback addresses (emulator `10.0.2.2`, LAN `192.168.x.x`, `10.x`, `172.16–31.x`), `api/config/api.php` switches to **development** mode and uses the local XAMPP database (`local_database`). Public hosts always use production mode and the existing `getDbConnection()`.

To force a mode, create `api/config/api.local.php` from `api.local.php.example` and set `'environment' => 'development'` or `'production'`.

## 3. CORS vs. Android network permissions

These are different mechanisms. Do not confuse them:

| | CORS | Android network access |
|---|---|---|
| Applies to | JavaScript running **in a browser** on another origin (for example a web dashboard on `http://localhost:5173`) | The native app's own HTTP calls |
| Configured in | `api/config/api.php` → `cors` (server) | `AndroidManifest.xml` + `res/xml/network_security_config.xml` (app) |
| Native Android app affected? | **No.** CORS headers are ignored by `HttpURLConnection`. | Yes |

API CORS behavior: exact-origin allow-list, `OPTIONS` preflight answered with `204`, no `*` wildcard, no `Access-Control-Allow-Credentials` (bearer tokens, not cookies). Development origins (`http://localhost`, `:3000`, `:5173`, `:8080`) are allowed only in development mode. Add production origins in `api.local.php`. Disabling authentication is **never** needed for local access.

Android side (already prepared):
- `android.permission.INTERNET` is in `AndroidManifest.xml` (unchanged).
- Android 9+ blocks plain `http://` by default. `res/xml/network_security_config.xml` allows cleartext **only** for `10.0.2.2`, `localhost`, `127.0.0.1` and the example LAN IP `192.168.1.10`. **Replace `192.168.1.10` with your computer's IP** before building for a physical phone. HTTPS hosts (the Vercel site) are unaffected.
- `AndroidManifest.xml` now references that file (`android:networkSecurityConfig`). This is the only manifest change.

## 4. Android integration (prepared classes)

The current app is a WebView wrapper around the website and was **not redesigned**. These classes were added for native screens to use:

```text
android-app/app/src/main/java/com/techborrow/app/api/
├── ApiConfig.java            configurable base URL (SharedPreferences), emulator/LAN presets
├── TokenStore.java           stores the bearer token privately; never logged
└── TechBorrowApiClient.java  HttpURLConnection + org.json client (no Gradle dependencies)
```

`android-app/build-apk.ps1` now compiles every `.java` file under `app/src/main/java` instead of only `MainActivity.java`.

### Configure the base URL at runtime

```java
// Emulator (default)
ApiConfig.setBaseUrl(context, ApiConfig.EMULATOR_BASE_URL);          // http://10.0.2.2/techborrow/api/v1/
// Physical phone on Wi-Fi
ApiConfig.setBaseUrl(context, "http://192.168.1.10/techborrow/api/v1/");
// Production
ApiConfig.setBaseUrl(context, "https://your-domain.example/api/v1/");
```

### Mapping the app's features to the client

| # | Feature | Client method | Endpoint |
|---|---|---|---|
| 1 | Log in | `login(email, password, deviceName, cb)` (stores the token) | `POST /auth/login` |
| 2 | Current user | `me(cb)` | `GET /auth/me` |
| 3 | Dashboard | `dashboard(cb)` | `GET /dashboard` |
| 4 | Browse equipment | `listEquipment(search, categoryId, requestableOnly, cb)`, `categories(cb)` | `GET /equipment`, `GET /categories` |
| 5 | Equipment details | `equipmentDetails(id, start, due, cb)` | `GET /equipment/{id}` |
| 6 | Submit request | `submitRequest(purpose, room, start, due, items, cb)` | `POST /requests` |
| 7 | Request history | `listRequests(status, cb)`, `requestDetails(id, cb)` | `GET /requests`, `GET /requests/{id}` |
| 8 | Currently borrowed | `myBorrowedItems(cb)` | `GET /my-borrowed-items` |
| 9 | Return history | `returnHistory(cb)` | `GET /return-history` |
| 10 | Announcements | `announcements(cb)` | `GET /announcements` |
| 11 | Notifications | `notifications(unreadOnly, cb)`, `markNotificationRead(id, cb)` | `GET /notifications`, `POST /notifications/{id}/read` |
| 12 | Update profile | `updateProfile(name, email, dept, newPw, confirmPw, cb)` | `PUT /profile` |
| 13 | Log out | `logout(cb)` (always clears the local token) | `POST /auth/logout` |

Example:

```java
TechBorrowApiClient api = new TechBorrowApiClient(this);
api.login(email, password, android.os.Build.MODEL, new TechBorrowApiClient.Callback() {
    @Override public void onResult(TechBorrowApiClient.ApiResponse r) {
        if (r.success) {
            api.dashboard(new TechBorrowApiClient.Callback() {
                @Override public void onResult(TechBorrowApiClient.ApiResponse d) { /* render d.dataObject() */ }
            });
        } else {
            Toast.makeText(MainActivity.this, r.message, Toast.LENGTH_LONG).show(); // e.g. "Invalid login credentials or inactive account."
        }
    }
});
```

Callbacks run on the main thread. Any `401` clears the stored token, so the app should return to its login screen. `r.errors` holds the field messages for `422`.

### Build

```powershell
cd C:\xampp\htdocs\techborrow\android-app
.\build-apk.ps1        # requires Android SDK build-tools 36.1.0 + platform android-36.1 and JDK 17
```

## 5. Troubleshooting

| Symptom | Cause / fix |
|---|---|
| Phone: "Cannot reach the TechBorrow server" | Wrong IP, different Wi-Fi, or Windows Firewall blocking port 80. Test the URL in the phone's browser first. |
| `CLEARTEXT communication … not permitted` | Your IP is not in `network_security_config.xml`. Add it and rebuild. |
| Emulator works, phone doesn't | The emulator uses `10.0.2.2` and the phone needs the LAN IP. Change it with `ApiConfig.setBaseUrl`. |
| `503 The database is currently unavailable` | MySQL not running, or `local_database` settings wrong. On a public host: `config/database.local.php` missing. |
| Every call returns 401 "missing" through Apache | A proxy/CGI setup is dropping the header. `api/.htaccess` already forwards `Authorization`. Check that `.htaccess` is allowed (`AllowOverride All`). |
| Times look 7 h off | PHP and MySQL timezones differ on this XAMPP (see Known limitations in `API-AND-POSTMAN.md`). |

## 6. Development vs production checklist

- [ ] Production: HTTPS only; remove the development IPs from `network_security_config.xml` for release builds.
- [ ] Production: `api/config/api.local.php` with `'environment' => 'production'`, `production_origins` set only if a browser client needs CORS, `docs.enabled_in_production` left `false` (or IP-restricted).
- [ ] Do not import `docs/demo-accounts.sql` or `docs/api-test-fixtures.sql` in production.
- [ ] Rotate the live DB password and remove `config/database.local.php` from Git (it is currently tracked, see `SUBMISSION.md`).
