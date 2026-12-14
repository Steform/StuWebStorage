<p align="center">
  <img src="public/images/storage/cloud-hero.svg" alt="StuWebStorage" width="120">
</p>

<h1 align="center">StuWebStorage</h1>

<p align="center">
  <strong>Encrypted cloud storage platform with controlled sharing and multi-user administration.</strong><br>
  Built for self-hosting, secure by default, and tested like a real product.
</p>

<p align="center">
  <img src="https://img.shields.io/badge/PHP-8.4%2B-777BB4?logo=php&logoColor=white" alt="PHP 8.4+">
  <img src="https://img.shields.io/badge/Symfony-8.1-000000?logo=symfony&logoColor=white" alt="Symfony 8.1">
  <img src="https://img.shields.io/badge/Doctrine-ORM_3-F56D39?logo=doctrine&logoColor=white" alt="Doctrine ORM 3">
  <img src="https://img.shields.io/badge/Tests-269_passing-16a34a?logo=phpunit&logoColor=white" alt="269 tests">
  <img src="https://img.shields.io/badge/Static_analysis-PHPStan-6f42c1" alt="PHPStan">
  <img src="https://img.shields.io/badge/i18n-5_locales-0ea5e9" alt="5 locales">
</p>

---

## Why this project exists

StuWebStorage addresses a concrete need: **host your own files** without relying on a SaaS, while keeping guarantees close to a commercial product — encryption at rest, granular sharing, hardened authentication, per-user quotas, and a full admin console.

This is not a demo CRUD. It is a **production-minded** application: 117 business classes, 26 migrations, 269 automated tests, end-to-end HTTP contracts, and a service-oriented, testable architecture.

---

## Visual overview

> Screenshots below are listed in [`docs/screenshots/screenshot.md`](docs/screenshots/screenshot.md).  
> Drop your PNG files in once ready — the README is already wired to display them.

### Home & authentication

| Home (light) | Login | TOTP verification |
|:---:|:---:|:---:|
| ![Home](docs/screenshots/01-home-hero-light.png) | ![Login](docs/screenshots/02-login-form.png) | ![TOTP](docs/screenshots/03-login-totp.png) |

### Files space

| Table view | Grid view | Media preview |
|:---:|:---:|:---:|
| ![Table](docs/screenshots/10-files-table-view-light.png) | ![Grid](docs/screenshots/11-files-grid-view.png) | ![Preview](docs/screenshots/20-files-media-preview.png) |

### Public sharing

| File landing | Password protection | Folder landing |
|:---:|:---:|:---:|
| ![Public file](docs/screenshots/40-public-file-landing.png) | ![Password](docs/screenshots/41-public-file-landing-password.png) | ![Public folder](docs/screenshots/43-public-folder-landing.png) |

### Administration (Godview)

| All-users view | User management | Site settings |
|:---:|:---:|:---:|
| ![Godview](docs/screenshots/50-admin-godview-all-users.png) | ![Users](docs/screenshots/52-admin-users-list.png) | ![Settings](docs/screenshots/55-admin-settings-access-gate.png) |

---

## Key features

### Secure storage

- **AES-256-CBC encryption at rest** — segmented v2 format for large files, streaming without memory blow-up
- **Chunked upload** (8 MB chunks) — reliable transfer of large files
- **Full folder tree** — create, rename, move, delete, properties
- **Per-user quota** — real-time tracking of used and remaining space
- **Advanced search** — text filter + glob patterns (`*.pdf`, `report*`)
- **In-browser text editing** — edit `.txt`, `.md`, `.json`, `.yaml`, and other plain-text files (owner only) with CodeMirror and Markdown preview

### Controlled sharing

- **Public links** — files and folders, with configurable expiration
- **Share password** — generation, secure vault, rate limiting
- **Email verification (TOTP)** — challenge before public download
- **Friends sharing** — named grants with fine-grained revocation
- **Dedicated landing pages** — polished UX for anonymous recipients
- **Folder ZIP** — bundled download (configurable limits)

### Authentication & security

- **Email / password login** with remember-me policy
- **Email TOTP** on every login (can be disabled per user)
- **Trusted devices** — controlled memorization, admin revocation
- **Session invalidation** — server-side session versioning
- **Site access gate** — public lock with secret bypass note
- **Symfony rate limiters** — brute-force protection on sensitive endpoints
- **Granular roles** — `ROLE_SHARE`, `ROLE_SHARE_SEND`, `ROLE_SHARE_PUBLIC`, `ROLE_SHARE_FRIENDS`

### Administration

- **Godview** — cross-user view of all storage spaces
- **User management** — invitation, roles, soft/hard delete with restorable snapshot
- **Site settings** — access gate, email templates
- **Download audit** — access traceability

### User experience

- **5 languages** — FR, EN, DE, LT, NO
- **Light / dark theme** — persisted per device
- **UI preferences** — table/grid view, columns, sort order remembered
- **Responsive interface** — mobile-first files space
- **Toasts & modals** — immediate feedback, no unnecessary reloads

---

## Architecture

```mermaid
flowchart TB
    subgraph Client
        Browser[Browser]
        PublicLanding[Public landing /p/]
    end

    subgraph Symfony["Symfony 8 — HTTP layer"]
        Controllers[Controllers]
        Security[Security + Authenticator]
        Subscribers[Event Subscribers]
    end

    subgraph Services["Business layer"]
        FileSvc[FileEncryptionService\nChunkedUploadService\nUserStorageQuotaService]
        ShareSvc[PublicShareService\nFriendsShareService\nShareAuthorizationService]
        AuthSvc[TotpChallengeService\nTrustedDeviceService]
        AdminSvc[UserManagementService\nRoleGovernanceService]
    end

    subgraph Persistence
        Doctrine[(Doctrine ORM / MySQL)]
        Disk[(Encrypted files\nvar/storage)]
    end

    Browser --> Controllers
    PublicLanding --> Controllers
    Controllers --> Security
    Controllers --> Services
    Services --> Doctrine
    FileSvc --> Disk
    Subscribers --> Controllers
```

### Design principles

| Principle | Implementation |
|-----------|----------------|
| **Testable services** | Business logic outside controllers, dependency injection |
| **HTTP contracts** | Functional tests locking markup and routes |
| **DTO / ViewModels** | `FilesPageViewModel`, `UserFilesCapabilities` — decoupled templates |
| **Event subscribers** | Locale, theme, storage gate, request correlation |
| **Versioned migrations** | 26 Doctrine migrations, schema validated in CI |
| **Externalized config** | `.env` for keys, quotas, TTLs, rate limits |

---

## Tech stack

| Layer | Technologies |
|-------|-------------|
| **Backend** | PHP 8.4+, Symfony 8.1, Doctrine ORM 3, DBAL 4 |
| **Frontend** | Twig, Bootstrap 5, modular vanilla JavaScript |
| **Security** | Symfony Security, OpenSSL AES-256-CBC, HTML Sanitizer |
| **Quality** | PHPUnit 11 (269 tests, 1785 assertions), PHPStan 2 |
| **Ops** | Monolog, Migrations, Rate Limiter, Mailer |

---

## Quick start

### Prerequisites

- PHP ≥ 8.4 with `ctype`, `iconv`, `gd`, `openssl` extensions
- Composer 2
- MySQL / MariaDB or PostgreSQL
- Node.js **not required** — static assets served from `public/`

### Installation

```bash
git clone <repo-url> stuwebstorage
cd stuwebstorage

composer install

cp .env.exemple .env.local
# Edit .env.local: DATABASE_URL, APP_SECRET, APP_FILE_ENCRYPTION_KEY, MAILER_DSN, DEFAULT_URI, …

php bin/console doctrine:migrations:migrate --no-interaction
php bin/console cache:clear
```

File type icons use **Symfony UX Icons** (`vscode-icons`). Offline SVG assets live under `assets/icons/vscode/` and are **versioned in git** — a fresh clone does not need `import-icons` unless mappings changed.

When you add or change extension mappings in `config/icons/mappings/`:

```bash
php bin/console app:file-icons:export   # refresh config/icons/vscode-icons-used.txt
composer import-icons                   # download new SVGs (requires symfony/http-client)
composer validate-icons                 # Iconify + manifest + local SVG contract
```

Ambiguous extensions (`.ts`, `.mts`, `.m`, `.mod`, `.key`, `.off`, `.ai`) are documented in `config/icons/mappings/overrides.yaml`. Extensionless filenames (`Dockerfile`, `Makefile`, …) are listed in `config/icons/mappings/filenames.yaml`.

Missing icons do not break `/files`: `ignore_not_found: true` in UX Icons config plus a Twig fallback to `default-file`.

Open `/setup` to create the first administrator, then `/` to access the platform.

### Environment configuration

Copy [`.env.exemple`](.env.exemple) to `.env.local` and configure every variable below.  
Symfony merges `.env` (defaults shipped with the repo) with `.env.local` (your machine-specific overrides).

| Variable | Required | Purpose |
|----------|:--------:|---------|
| `APP_ENV` | yes | Runtime environment (`dev`, `prod`, `test`) |
| `APP_DEBUG` | yes | `1` in development, `0` in production |
| `KERNEL_CLASS` | yes | Symfony kernel class (`App\Kernel`) |
| `APP_SECRET` | yes | CSRF, remember-me, internal signing |
| `DATABASE_URL` | yes | Database connection (MySQL/MariaDB or PostgreSQL) |
| `MAILER_DSN` | yes | E-mail transport (SMTP, `null://null` for tests) |
| `DEFAULT_URI` | yes | Public base URL (absolute links from CLI) |
| `APP_TOTP_CHALLENGE_TTL_SECONDS` | yes | TOTP code lifetime (login, profile changes) |
| `APP_INVITATION_TOKEN_TTL_SECONDS` | yes | User invitation link lifetime |
| `APP_TOTP_EMAIL_FROM` | yes | Sender address for TOTP and invitation e-mails |
| `APP_PUBLIC_DOWNLOAD_CHALLENGE_TTL_SECONDS` | yes | Public download TOTP lifetime |
| `APP_PUBLIC_DOWNLOAD_CHALLENGE_COOLDOWN_SECONDS` | yes | Delay before resending a public-download code |
| `APP_PUBLIC_DOWNLOAD_CHALLENGE_MAX_RESEND_COUNT` | yes | Max resend attempts per public download session |
| `APP_FILE_ENCRYPTION_KEY` | yes | AES-256 key for files encrypted at rest |
| `APP_FILES_STORAGE_ENABLED` | yes | Enable storage module (`1` / `0`) |
| `APP_USER_STORAGE_QUOTA_BYTES` | yes | Default user quota in bytes (`0` = unlimited) |
| `APP_ZIP_EXTRACT_MAX_TOTAL_BYTES` | no | Max decompressed ZIP content per extraction for standard users (default 100 GiB) |
| `APP_ZIP_EXTRACT_ADMIN_MAX_TOTAL_BYTES` | no | Elevated limit for `ROLE_ADMIN` actors (default 100 GiB) |
| `APP_ZIP_EXTRACT_MAX_FILE_COUNT` | no | Max files inside one archive (standard users) |
| `APP_ZIP_EXTRACT_ADMIN_MAX_FILE_COUNT` | no | Max files for admin extraction |
| `APP_ZIP_EXTRACT_MAX_SECONDS` | no | Wall-clock budget per extraction job (standard users) |
| `APP_ZIP_EXTRACT_ADMIN_MAX_SECONDS` | no | Wall-clock budget for admin extraction |
| `APP_ZIP_EXTRACT_BATCH_SIZE` | no | File entries processed per extraction tick |
| `APP_ZIP_EXTRACT_MAX_COMPRESSION_RATIO` | no | Zip-bomb guard (uncompressed / compressed) |

**Generate secrets locally:**

```bash
# APP_SECRET (32 hex chars)
php -r "echo bin2hex(random_bytes(16)), PHP_EOL;"

# APP_FILE_ENCRYPTION_KEY (64 hex chars = 32 bytes; any other length refuses to start).
# Writes .env only when the variable is missing or empty. An existing value is left untouched.
php -r '$p=".env"; $e=is_file($p)?file_get_contents($p):""; if(preg_match("/^APP_FILE_ENCRYPTION_KEY=\S+/m",$e)){fwrite(STDOUT,"APP_FILE_ENCRYPTION_KEY already set\n"); exit(0);} $k=bin2hex(random_bytes(32)); $e=preg_match("/^APP_FILE_ENCRYPTION_KEY=/m",$e)?preg_replace("/^APP_FILE_ENCRYPTION_KEY=.*$/m","APP_FILE_ENCRYPTION_KEY=$k",$e,1):rtrim($e)."\nAPP_FILE_ENCRYPTION_KEY=$k\n"; file_put_contents($p,$e); fwrite(STDOUT,"APP_FILE_ENCRYPTION_KEY written to .env\n");'
```

**Local mail catcher (dev):** point `MAILER_DSN` to Mailpit or Mailhog, e.g. `smtp://127.0.0.1:1025`.

**Never commit** `.env.local`, production credentials, or a real `APP_FILE_ENCRYPTION_KEY`.

### Runtime permissions (PHP / Apache)

PHP must be able to **create and write** under `var/` (cache, logs, encrypted files, chunk uploads, encrypt jobs `var/tasks`, ZIP extract, bug-report screenshots, locale config). A directory owned by the deploy user with mode `775` causes `mkdir(): Permission denied` at encrypt finalize — the UI then shows the misleading “server unreachable” message.

Run the root script **as the PHP/Apache user** (Debian: `www-data`):

```bash
# Apply mkdir + chmod 2775 on runtime trees, then probe write access
sudo -u www-data ./fix-runtime-permissions.sh

# Verify only
sudo -u www-data ./fix-runtime-permissions.sh --check
```

If `var/tasks` (or any runtime dir) belongs to the deploy account, fix ownership **once** as root, then re-check as `www-data`:

```bash
sudo ./fix-runtime-permissions.sh --web-user www-data
sudo -u www-data ./fix-runtime-permissions.sh --check
```

The script does **not** chmod `src/`, `public/`, or `vendor/`. Details: [`docs/epics/EPIC-PERM-droits-runtime.md`](docs/epics/EPIC-PERM-droits-runtime.md).

---

## Tests & quality

```bash
# Full suite
./vendor/bin/phpunit

# Static analysis
composer analyse

# File icon mappings contract (YAML, Iconify, local SVG)
composer validate-icons
```

| Metric | Value |
|--------|-------|
| Test files | 89 |
| Tests run | 269 |
| Assertions | 1,800 |
| Functional coverage | Files, Share, Admin, Home, Infrastructure |

**Functional** tests validate HTTP contracts (routes, markup, translations, permissions). **Unit** tests cover encryption, quotas, rate limiting, and admin scope resolution.

---

## Project structure

```
StuWebStorage/
├── config/              # Symfony, security, services, rate limiters
├── migrations/          # Doctrine schema (26 versions)
├── public/              # Entry point, CSS/JS, assets
├── src/
│   ├── Controller/      # HTTP — Files, Admin, Public, Profile, Setup
│   ├── Entity/          # User, SharedFile, Folder, ShareGrant, …
│   ├── Service/         # Business logic (File, Share, Auth, Admin, Site)
│   ├── Security/        # Authenticator, password holders
│   ├── EventSubscriber/ # Locale, theme, gates, session
│   └── Dto/             # ViewModels for Twig
├── templates/           # Twig — files, admin, public landing, emails
├── tests/               # Functional + Unit (269 tests)
├── translations/        # messages.{fr,en,de,lt,no}.yaml
└── docs/screenshots/    # README screenshots (see screenshot.md)
```

---

## Security notes

### Vault script fingerprint

The vault page shows the SHA-256 of the three scripts that tab received, concatenated in this order:

1. `public/js/vendor/hash-wasm-argon2-4.12.0.js`
2. `public/js/zk01.js`
3. `public/js/zk-vault.js`

The reference is the **forge release of the tag you deploy**, read outside the site. On a checkout of that tag, before you install it:

```bash
php bin/console app:release:zk-script-fingerprint
```

Stdout is one line: 64 lowercase hex digits, a space, then `zk-scripts`. Paste that line into the release description. Compare the tab with that line.

The line stays in the release description. It is not a file under `public/`, not a template value, and not an HTTP response. The page does not download it. Running the command on the instance that serves the scripts does not count: that machine can print a hash of whatever it is serving. A script changed after the tag makes the tab and the release line diverge. That is the signal.

### Legacy storage purge

Current files are **CVF3** (server AES-256-GCM) and **ZK01** (client vault). The purge removes every older storage version and every row that is not one of those two:

- CVF2
- v1, the old base64 blob, including files larger than 16 MiB
- a `.dat` that is neither CVF3 nor ZK01 (`unreadable`)
- a row whose `.dat` is already gone (`missing`): the row goes, nothing else is unlinked

CVF3 and ZK01 stay, row and file. A CVF3 whose first four bytes are still `CVF3` stays even when the body is truncated. A row stored as `zk01` is not probed and is not deleted.

Read the dry-run before deleting. `unreadable` and `missing` are listed with their ids. A CVF3 whose magic is gone would appear in that list and would be deleted.

```bash
php bin/console app:files:purge-legacy-cipher --dry-run
php bin/console app:files:purge-legacy-cipher --execute
```

`--execute` is not reversible. It does not rewrite ancestors into CVF3 or ZK01. The operations-center purge of a finished encrypt job is a different command: it drops job metadata and leaves the live `.dat` in place.

- Never commit `.env.local`, production secrets, or `APP_FILE_ENCRYPTION_KEY`
- Back up ciphertext from `var/shared` only. Do not copy `.env` with it. Do not copy `var/plain` (plaintext scratch removed at the end of the request; a crash can leave a file there) or `var/tasks` (plaintext kept up to 24 hours so a failed encryption can be retried). Copying all of `var/` is wider than a ciphertext backup.
- Use [`.env.exemple`](.env.exemple) as the reference template; keep real values only in `.env.local`
- Key rotation requires re-encrypting existing files (not automated)
- The site access gate is an **additional** control, not a substitute for authentication
- Public shares expire — check TTLs in configuration

---

## Roadmap

- [ ] REST API / WebDAV for desktop client integration
- [ ] Optional end-to-end encryption (user-held key)
- [ ] Upload antivirus scanning
- [ ] Admin analytics dashboard
- [ ] GitHub Actions CI (PHPUnit + PHPStan + deploy)

---

## Author

**Stéphane H.** — Full-stack PHP / Symfony development  
Personal project focused on software engineering, security, and UX.

---

<p align="center">
  <sub>StuWebStorage — Encrypted storage, controlled sharing, tested code.</sub>
</p>
