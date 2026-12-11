# KILLZONE Backend

Backend API for **KILLZONE**, a Call of Duty: Mobile room and tournament platform. It is a modular PHP monolith built to run on ordinary **shared hosting** (cPanel / DirectAdmin, Apache or LiteSpeed, PHP 8.2+, MySQL 8 or MariaDB 10.6+). It needs no Node, Redis, queue worker or WebSocket service.

- Every user-facing message is in Persian (`app/Lang/fa.php`). Money is stored as integer Toman. Percentages are stored as basis points (1000 bps = 10%).
- API reference: [`api.md`](api.md) (human-readable) and [`docs/openapi.json`](docs/openapi.json) (OpenAPI 3). Both are generated from the code; see [Regenerating the documentation](#regenerating-the-documentation).
- Business rules that still need the Owner's confirmation are listed in [`docs/UNRESOLVED_DECISIONS.md`](docs/UNRESOLVED_DECISIONS.md).

---

## 1. Requirements

| Item | Minimum |
|---|---|
| PHP | 8.2 or newer (8.3/8.4 tested), CLI and web SAPI on the **same** version |
| PHP extensions | `pdo_mysql`, `json`, `mbstring`, `openssl`, `sodium`, `fileinfo`, `gd`, `curl` |
| Database | MySQL 8.0+ or MariaDB 10.6+ (InnoDB, `utf8mb4`) |
| Web server | Apache or LiteSpeed with `mod_rewrite` (`.htaccess` files are included) |
| Cron | cPanel "Cron Jobs" (or any external HTTP cron service) |
| Mail | One SMTP mailbox (for OTP codes and admin temporary passwords) |

On cPanel, open **Select PHP Version** (or **MultiPHP Manager**), choose 8.2 or newer, and enable the extensions above.

## 2. Directory layout

```
killzone/                 <- project root, OUTSIDE the web root when possible
├── app/                  application code (modules, core, services)
├── bin/                  CLI tools: install.php, migrate.php, gen-docs.php
├── cron/run.php          CLI cron entry point
├── database/             migrations + catalog seeds
├── docs/                 openapi.json, endpoint doc sources, unresolved decisions
├── public/               <- the ONLY directory that should be web-accessible
│   ├── index.php         front controller
│   └── .htaccess
├── storage/              logs, uploads, private files, backups (never public)
├── tests/
├── vendor/               Composer dependencies
├── config.php            your configuration (create it from config.example.php)
└── .env                  your secrets (create it from .env.example)
```

## 3. Installation on shared hosting

### 3.1 Upload the code

1. Pick a folder **outside** `public_html`, for example `/home/ACCOUNT/killzone`.
2. Upload the repository there (cPanel **File Manager** → Upload → Extract a zip, or `git clone` if your host offers Git/SSH).

### 3.2 Install dependencies (`vendor/`)

The application has **no runtime Composer packages**. `vendor/` only provides the autoloader (PHPUnit is a dev-only dependency).

- **With SSH and Composer:**
  ```bash
  cd /home/ACCOUNT/killzone
  composer install --no-dev --optimize-autoloader
  ```
- **Without SSH:** run the same command on your own computer (same PHP major version), zip the resulting `vendor/` folder, upload it to the project root and extract it. Do not upload a `vendor/` built with dev dependencies to production unless you also want to run the tests there.

### 3.3 Point the web server at `public/`

**Preferred: document root = `public/`.**
In cPanel, open **Domains** (or **Subdomains**), edit the API domain (for example `api.example.com`) and set its document root to `/home/ACCOUNT/killzone/public`. Nothing else in the project is then reachable over HTTP.

**Fallback: the document root cannot be changed.**
Upload the whole project into the document root. The root [`.htaccess`](.htaccess) then:

- rewrites every request into `public/`;
- returns 403 for `app/`, `bin/`, `config*`, `cron/`, `database/`, `docs/`, `storage/`, `tests/`, `vendor/`, dot-files, `composer.*`, `phpunit.xml`, `README.md` and `api.md`;
- denies `.env` and `config.php` outright.

After installing, test the fallback. `https://api.example.com/.env`, `/config.php`, `/storage/logs/` and `/vendor/autoload.php` must all return **403 or 404**. If any of them is served, your host ignores `.htaccess`. Stop and move the project out of the web root.

If the API lives in a sub-folder (for example `https://example.com/killzone`), set `APP_BASE_PATH=/killzone`.

### 3.4 Create the database

cPanel → **MySQL Databases**:

1. Create a database (for example `ACCOUNT_killzone`).
2. Create a user with a long random password.
3. Add the user to the database with **ALL PRIVILEGES**. Migrations need `CREATE`, `ALTER`, `INDEX` and `REFERENCES`. After installation you may reduce this to `SELECT, INSERT, UPDATE, DELETE, LOCK TABLES` and grant DDL again only while you run migrations.

### 3.5 Configure

```bash
cp config.example.php config.php
cp .env.example .env
```

Edit `.env` (keep it outside `public/`; it is denied by `.htaccess` anyway):

| Variable | What to set |
|---|---|
| `APP_ENV` | `production` |
| `APP_URL` | `https://api.example.com` |
| `APP_KEY` | 32 random bytes: `php -r "echo 'base64:'.base64_encode(random_bytes(32)).PHP_EOL;"`. This key signs tokens and encrypts bank cards. **Back it up. If you lose it, every stored card number becomes unreadable.** |
| `DB_*` | database host, name, user, password |
| `REQUIRE_HTTPS` | `true` (see [§7](#7-https-enforcement)) |
| `TRUSTED_PROXIES` | empty, or your CDN/proxy ranges (see [§8](#8-trusted-proxies-and-the-real-client-ip)) |
| `CORS_ALLOWED_ORIGINS` | exact origin(s) of a browser admin panel, if any. The Android app does not need CORS. |
| `SMTP_*` | see [§5](#5-smtp-setup) |
| `CRON_HTTP_TOKEN` | a long random string, only if you use the HTTP cron trigger |
| `INSTALL_TOKEN` | a long random string (at least 16 characters), only for the web installer |
| `OWNER_*` | only for the CLI installer; delete these lines afterwards |

Make `storage/` and its sub-folders writable by PHP (usually `chmod 750` for directories, `640` for files; on suPHP/LSAPI hosts the files belong to your account already).

### 3.6 Run the installer (migrations, catalog seeds, the single Owner)

There are two ways. Both apply every migration, seed the permission/role catalog, the example rank tiers, the first season and the ticket categories, and create **exactly one Owner**. Both refuse to run again once an Owner exists (`storage/private/installed.lock` plus a database check).

**A. CLI (SSH or cPanel Terminal):**
```bash
php bin/install.php
```
It reads `OWNER_USERNAME`, `OWNER_PASSWORD` and `OWNER_EMAIL` from `.env`, or prompts for them (the password prompt is hidden). The username must match `[a-z0-9_.-]{4,64}`. The password needs at least 12 characters with both letters and digits. Remove the `OWNER_*` lines from `.env` afterwards.

**B. Web installer (no SSH):** set `INSTALL_TOKEN` in `.env`, then send one request:
```bash
curl -X POST https://api.example.com/api/v1/install \
  -H "Content-Type: application/json" \
  -H "X-Install-Token: <INSTALL_TOKEN>" \
  -d '{"owner_username":"boss","owner_password":"<12+ chars, letters+digits>","owner_email":"owner@example.com"}'
```
A wrong or missing token returns `403 install_token_invalid`. A second call after a successful install returns `409 already_installed`. **Delete `INSTALL_TOKEN` from `.env` right after installing.**

Later schema upgrades: `php bin/migrate.php migrate` (other commands: `status`, `rollback`, `seed`).

### 3.7 Smoke test

```bash
curl https://api.example.com/api/v1/system/health
curl https://api.example.com/api/v1/system/info
```

Then log in as the Owner with `POST /api/v1/admin/auth/login`. Configure SMTP, deposit destination cards, fees and modules through `/api/v1/owner/settings/{group}`, and create admins with `POST /api/v1/owner/admins`. Admins receive a random username and a 16-character temporary password by email only, and must change it on first login.

## 4. Cron (cPanel)

Scheduled work: starting scheduled rooms, expiring restrictions and suspensions, season rollover, the push-notification outbox, and retention cleanup. Every task holds a database lease lock, so overlapping or duplicate runs never execute a task twice.

**Recommended: CLI cron.** In cPanel → **Cron Jobs**, add one job that runs **every minute** (`* * * * *`):

```
/usr/local/bin/php /home/ACCOUNT/killzone/cron/run.php >> /home/ACCOUNT/killzone/storage/logs/cron.log 2>&1
```

Use the PHP binary your host documents for the selected version (often `/usr/local/bin/php`, `/opt/cpanel/ea-php82/root/usr/bin/php` or `/usr/local/bin/ea-php82`). `cron/run.php` runs all tasks: `rooms`, `restrictions`, `suspensions`, `seasons`, `push`, `cleanup`. If your host limits CPU, you can split the tasks:

| Schedule | Command |
|---|---|
| every minute | `php …/cron/run.php rooms push` |
| every 5 minutes | `php …/cron/run.php restrictions suspensions seasons` |
| daily (for example 04:00) | `php …/cron/run.php cleanup` |

**Alternative: HTTP trigger** (for hosts without cron or with too coarse a cron). Set `CRON_HTTP_TOKEN` and call it every minute from an external cron service:

```bash
curl -fsS -X POST "https://api.example.com/api/v1/cron/run" -H "X-Cron-Token: <CRON_HTTP_TOKEN>"
# optional: ?tasks=rooms,push
```

A wrong token returns `403 cron_forbidden`. Prefer the CLI, which does not consume web workers and cannot be reached from the internet.

## 5. SMTP setup

OTP login codes and admin temporary passwords are sent only by SMTP. Use a real mailbox, for example one created under cPanel → **Email Accounts**, or a transactional provider.

1. Fill in `.env`: `SMTP_HOST`, `SMTP_PORT` (587 with `SMTP_ENCRYPTION=tls`, or 465 with `ssl`), `SMTP_USERNAME`, `SMTP_PASSWORD`, `SMTP_FROM_EMAIL`, `SMTP_FROM_NAME`. The Owner can also override them at runtime in the `smtp` settings group; the password is stored encrypted and shown masked.
2. Test: `POST /api/v1/owner/smtp/test` with `{"email":"you@example.com"}`.
3. For deliverability to Gmail (all players use @gmail.com), publish **SPF**, **DKIM** (cPanel → Email Deliverability) and a **DMARC** record for the sending domain.
4. `MAIL_DRIVER=log` writes mails to the log instead of sending them. Use it only for local development, never in production.

If SMTP fails, OTP requests return the same `503 mail_failed` for every address (no account enumeration). Creating an admin is rolled back if the email cannot be delivered.

## 6. Firebase push notifications (optional)

In-app notifications work through polling (`GET /api/v1/notifications`, `poll_after_seconds`) without Firebase. Push is an optional extra:

1. In the Firebase console, create a project, then go to Project settings → Service accounts → **Generate new private key**.
2. Upload the JSON file **outside the web root**, for example `/home/ACCOUNT/killzone/storage/private/firebase.json`, with permission `600`. The backend refuses a credentials file located inside `public/` (`inside_public_root`).
3. Set `FIREBASE_PROJECT_ID` and `FIREBASE_CREDENTIALS_PATH` (absolute path), or the `firebase` settings group.
4. Enable the `push` module: `PUT /api/v1/owner/modules` with `{"values":{"push":true},"confirm_password":"…"}`.
5. Validate with `POST /api/v1/owner/push/test`.

Pushes are queued in an outbox and sent by the `push` cron task. An invalid configuration is reported to the Owner and never blocks in-app notifications.

## 7. HTTPS enforcement

- Issue a certificate (cPanel → **SSL/TLS Status** → AutoSSL / Let's Encrypt).
- `public/.htaccess` redirects HTTP to HTTPS (it honours `X-Forwarded-Proto: https` from a CDN).
- `REQUIRE_HTTPS=true` additionally makes the application reject any non-HTTPS request with `403 https_required`. Behind a CDN, `X-Forwarded-Proto` is trusted only from `TRUSTED_PROXIES` (next section).
- In production, responses carry `Strict-Transport-Security`. Only enable HSTS preload once you are sure every subdomain serves HTTPS.

## 8. Trusted proxies and the real client IP

Rate limits, login lockouts, IP blocks and audit logs all depend on the client IP. By default the backend uses `REMOTE_ADDR` and **ignores** `X-Forwarded-For`, so spoofed headers have no effect.

If the API sits behind a CDN or reverse proxy, list the proxy's egress ranges in `TRUSTED_PROXIES` (comma-separated IPs or CIDRs, for example the published Cloudflare or ArvanCloud ranges). Set `FORWARDED_HEADER` to the header that proxy sets (`x-forwarded-for`, or `cf-connecting-ip` for Cloudflare). Forwarded headers are honoured only when the request comes from one of those addresses. Keep the list current, because a stale list makes every user share the proxy's IP and trip rate limits together.

## 9. CDN, WAF and DDoS guidance (and shared-hosting limits)

A shared host cannot absorb a volumetric attack. The application's own defences (rate limits per group, OTP cooldowns and caps, progressive admin lockouts, automatic temporary IP blocks, request-size limits) protect against abuse and credential stuffing, **not** against floods that saturate the server.

Recommended:

1. **Put a CDN/WAF in front** (Cloudflare, ArvanCloud or similar) in proxy mode, then configure `TRUSTED_PROXIES` as described above.
2. **Lock the origin:** allow only the CDN's IP ranges to reach the origin (host firewall or `Require ip …` in `.htaccess`), so attackers cannot bypass the CDN with the origin IP. Do not publish the origin IP in DNS records for other services.
3. **WAF rules:** rate-limit `/api/v1/auth/otp/*`, `/api/v1/admin/auth/login`, `/api/v1/uploads` and `/api/v1/install` at the edge. Block `/api/v1/install` entirely after installation. Challenge suspicious traffic, but never on API routes used by the Android app (apps cannot solve browser challenges).
4. **Do not cache** `/api/` responses at the CDN. They are personalised and carry `Cache-Control: no-store` (files: `private`).
5. **Body limits:** JSON bodies are capped at 1 MB and uploads at 8 MB (`security.max_*_body_bytes`, `LimitRequestBody` in `public/.htaccess`). Keep the CDN's limit at or below that.

Shared-hosting limits to plan for:

- CPU/RAM/entry-process caps (CloudLinux LVE) throttle PHP under load. Watch cPanel → **Resource Usage**, and move to a VPS when you routinely hit the limits.
- Cron usually has a 1-minute minimum. Scheduled rooms therefore start up to about one minute late.
- Long-running workers are not possible. Push delivery is batched per cron run.
- MySQL connection limits per account: keep `max_user_connections` in mind if you run a large tournament.
- Shared IPs can be blacklisted for mail. Use a reputable SMTP provider if OTP delivery suffers.

## 9.1 Publishing an app update (in-app updater)

The Android app asks `GET /api/v1/app/update?platform=android&build=<versionCode>` at launch and whenever it returns to the foreground. To ship a new version:

1. Raise `version:` in the app's `pubspec.yaml` (e.g. `1.4.0+14`; the number after `+` is the build number / Android `versionCode`) and build a **release APK signed with the same keystore as the installed app**. Android only installs an update over the existing app (keeping the user's data and sign-in) when the signature matches and the `versionCode` is higher.
2. Upload the APK somewhere served over **https** (a folder in `public_html`, an object store or a CDN). Note its size in bytes and its SHA-256 (`sha256sum killzone.apk`).
3. As the Owner (or an Admin with `app_releases.manage`), `POST /api/v1/admin/app-releases` with `version_name`, `build_number`, `release_notes`, `download_url`, and preferably `file_size` and `sha256`. The app refuses a download whose SHA-256 does not match.
4. Decide whether it is mandatory:
   - `is_mandatory: true` forces everyone on an older build to install it before they can use the app;
   - `min_supported_build: N` forces only builds below `N` to update (others see an optional update they can postpone).
5. `published: false` saves a draft clients do not see; publish later with `PATCH /api/v1/admin/app-releases/{id}` and `{"published": true}`. `DELETE` archives a release.

The update check is public and keeps working during maintenance, so an outdated client always learns it must update.

## 10. Backup and restore

What must be backed up together:

| Item | Why |
|---|---|
| The database | users, wallets, the immutable ledger, rooms, results, audit log |
| `storage/uploads/` and `storage/private/` | receipts, ticket attachments, images, Firebase credentials, install lock |
| `.env` / `config.php` | **`APP_KEY` is required to decrypt stored bank cards and verify tokens** |

**Backup** (daily via cron, kept off the web root and encrypted):

```bash
#!/bin/sh
set -e
TS=$(date +%Y%m%d-%H%M)
DIR=/home/ACCOUNT/killzone/storage/backups     # denied by .htaccess, outside public/
umask 077
mysqldump --single-transaction --routines --triggers --default-character-set=utf8mb4 \
  --defaults-extra-file=/home/ACCOUNT/.my.cnf ACCOUNT_killzone \
  | gzip | openssl enc -aes-256-cbc -pbkdf2 -salt -pass file:/home/ACCOUNT/.backup_pass \
  > "$DIR/db-$TS.sql.gz.enc"
tar -czf - -C /home/ACCOUNT/killzone storage/uploads storage/private \
  | openssl enc -aes-256-cbc -pbkdf2 -salt -pass file:/home/ACCOUNT/.backup_pass \
  > "$DIR/files-$TS.tar.gz.enc"
find "$DIR" -name '*.enc' -mtime +14 -delete
```

- Put the DB credentials in `~/.my.cnf` (`[client] user=… password=…`, permission `600`) instead of on the command line.
- The passphrase file must also be `600` and stored somewhere other than the backups themselves.
- **Copy backups off the server** (another provider or offline storage). A backup on the same account dies with the account. cPanel's own **Backup** feature is a useful extra layer, but it is not encrypted.
- Never put backups under `public/` or `public_html`.
- Store a copy of `APP_KEY` in a password manager.

**Restore:**

```bash
# 1. maintenance on (Owner API or settings group "maintenance"), stop the cron jobs
openssl enc -d -aes-256-cbc -pbkdf2 -pass file:/home/ACCOUNT/.backup_pass -in db-YYYYMMDD-HHMM.sql.gz.enc \
  | gunzip | mysql --defaults-extra-file=/home/ACCOUNT/.my.cnf ACCOUNT_killzone
openssl enc -d -aes-256-cbc -pbkdf2 -pass file:/home/ACCOUNT/.backup_pass -in files-YYYYMMDD-HHMM.tar.gz.enc \
  | tar -xzf - -C /home/ACCOUNT/killzone
# 2. restore the SAME APP_KEY in .env
php bin/migrate.php migrate         # apply pending migrations if the code is newer than the backup
# 3. verify the ledger: GET /api/v1/admin/finance/reconcile must return ok=true
# 4. maintenance off, re-enable cron
```

Test a restore on a staging database at least once before going live.

## 11. Running the tests

The tests need a **dedicated, disposable** MySQL/MariaDB database. It is wiped on every run, so never point it at production.

```bash
# one-time
mysql -u root -e "CREATE DATABASE killzone_test CHARACTER SET utf8mb4; \
  CREATE USER 'kz'@'localhost' IDENTIFIED BY 'kzpass'; GRANT ALL ON killzone_test.* TO 'kz'@'localhost';"
composer install            # includes PHPUnit (dev dependency)

vendor/bin/phpunit                          # everything
vendor/bin/phpunit --testsuite Unit         # pure unit tests + docs check
vendor/bin/phpunit --testsuite Feature      # HTTP-level tests through the real kernel
vendor/bin/phpunit --testsuite Concurrency  # parallel processes racing on real DB locks
```

Override the connection with `KZ_TEST_DB_HOST`, `KZ_TEST_DB_PORT`, `KZ_TEST_DB_DATABASE`, `KZ_TEST_DB_USERNAME` and `KZ_TEST_DB_PASSWORD`, or with a git-ignored `tests/config.testing.local.php`. The concurrency tests start several PHP worker processes (`tests/Concurrency/worker.php`), so they need `proc_open` and a database that allows several connections.

## 12. Regenerating the documentation

`api.md` and `docs/openapi.json` are generated. **Do not edit them by hand.**

- Route table: `app/Modules/*/routes.php`. Validation rules and message keys are read from the controllers.
- Hand-written summaries, notes and error lists: `docs/spec/*.php`.
- Real request/response examples: `docs/examples.json`, recorded from the test suite.

```bash
php bin/gen-docs.php            # rewrite api.md and docs/openapi.json
php bin/gen-docs.php --check    # exit 1 if stale or inconsistent with the code (also run by tests/Unit/DocsTest.php)

KZ_DOCS_CAPTURE=1 vendor/bin/phpunit --testsuite Feature   # refresh docs/examples.json from real responses
php bin/gen-docs.php
```

`--check` fails when a route is undocumented, a documented route, field, message key or error is not in the code, a captured status or message disagrees with the documentation, or the generated files are out of date.

## 13. Security notes for operators

- Never commit `.env`, `config.php`, `storage/` contents or backups (`.gitignore` covers them).
- There is no admin password recovery by design. The Owner issues new temporary passwords (`POST /api/v1/owner/admins/{id}/reset-password`). If the Owner loses their password, only the server operator can recover access, by writing a new hash (`App\Modules\Auth\AdminAuthService::hashPassword()`) into `admins.password_hash` for the Owner row directly in the database.
- Remove `INSTALL_TOKEN` and the `OWNER_*` values after installation.
- Rotate `CRON_HTTP_TOKEN` if it ever leaks. Rotating `APP_KEY` invalidates all sessions and requires re-encrypting stored cards, so treat it as permanent.
