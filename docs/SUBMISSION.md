# TechBorrow submission handoff

## Project

- **Title:** TechBorrow - Technical Equipment Borrowing and Inventory System
- **Repository:** https://github.com/medaliariza/techborrow
- **Website:** Vercel deployment URL (set in the Vercel project).
- **Android installer:** `TechBorrow.apk` in the repository root. The login and registration pages link directly to this file, served as a download on Vercel.
- **API documentation and Postman collection:** `docs/API-AND-POSTMAN.md` and `docs/TechBorrow.postman_collection.json`
- **Mobile REST API v1:** `/api/v1` (bearer tokens; migration `database/migrations/001_create_api_tokens.sql`), Swagger UI at `/api/docs`, spec `api/openapi.yaml`; setup in `docs/MOBILE-API-SETUP.md` and `docs/SWAGGER-DOCUMENTATION.md`
- **Testing and QA:** `docs/TechBorrow-QA-Test-Plan.pdf` (30 sample test cases; cases are proposed and marked Not Run until executed).
- **Presentation:** Open `docs/TechBorrow-Presentation.html` in a browser. Replace the presenter and member placeholders before presenting.

## Roles and test accounts

The application roles are `admin`, `instructor` (teacher), and `student`. Fresh database imports do not contain demo users. To create local/sample accounts, first import `database/techborrow_db.sql`, then import `docs/demo-accounts.sql` into the same database.

| Role | Email | Password |
|---|---|---|
| Admin | `demo.admin@example.test` | `BorrowDemo#2026` |
| Instructor / teacher | `demo.instructor@example.test` | `BorrowDemo#2026` |
| Student | `demo.student@example.test` | `BorrowDemo#2026` |

These are predictable, non-production demo credentials. Do not use them on a public deployment; replace the passwords and remove the accounts after testing. The accounts use the `DEMO` department and a sample student number.

## Local setup

1. Install XAMPP with PHP 8.2+ and MySQL/MariaDB; start Apache and MySQL.
2. Put the repository in `C:\xampp\htdocs\techborrow`.
3. Create a database named `techborrow_db`, then import `database/techborrow_db.sql`.
4. Optionally import `docs/demo-accounts.sql` to add the sample logins.
5. Create your own admin account from a terminal (instead of promoting a user in phpMyAdmin):
   `C:\xampp\php\php.exe scripts\create-admin.php` (run from `C:\xampp\htdocs\techborrow`; it asks for email, name, department and a hidden password).
   Options: `--generate-password` (prints a strong random password once), `--promote` (make an existing account an admin), `--live` (use the live database, asks you to type LIVE), `--help`.
6. Open `http://localhost/techborrow/` and sign in.
7. Connect the GitHub repository to Vercel and configure production database access for the deployment. Keep database credentials out of Git and use rotated credentials.
8. `BASE_URL` is `/techborrow` on localhost and empty on the public domain.

## Submission checklist

- [ ] Before redeploying, rotate the live database password: an older public commit contained a hard-coded credential. Update the host-only database config; deleting the old code does not remove it from Git history.
- [ ] Remove or rotate any default/demo accounts shown by the currently deployed login page. Never use the demo-account seed in production.
- [ ] Resolve the live database connection error, then test the public website from a device outside the development machine.
- [ ] Replace presenter/member placeholders in the presentation.
- [ ] Import the demo accounts only into the intended test database; verify each role can sign in.
- [ ] Install and smoke-test `TechBorrow.apk` on a supported Android device (Android 6.0 / API 23 or newer).
- [ ] Import the Postman collection, set `base_url`, and sign in to obtain a PHP session before trying protected actions.
- [ ] Execute the QA cases, record actual results, and update the initial bug log in the PDF/source notes.
- [ ] Upload the repository link, public site link, collection, QA PDF, APK, and presentation to the required classroom.

## Scope note

The web application is a PHP server-rendered app with HTML form handlers; the Postman collection's *Web form workflows* folder documents those session-based forms, which redirect and show flash messages. A separate JSON REST API (`/api/v1`) was added for the Android app as an additional interface; it reuses the same database and business rules and does not change the web workflows.
