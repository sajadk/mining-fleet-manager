# MM Miners: practical task

A Laravel 13 + Vue 3 (Inertia) app in which a logged-in user manages their mining machines. Built on the official Laravel Vue starter kit (Fortify auth).

```bash
composer install && npm ci
cp .env.example .env && php artisan key:generate
php artisan migrate
npm run build
php artisan test          # requires the PHP gd extension
composer run dev          # http://localhost:8000
```

---

## Part 1: what's implemented and where

| Requirement                                       | Implementation                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                  |
| ------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Register / log in                                 | Laravel Fortify via the starter kit.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| **2FA (TOTP)**                                    | Fortify's `twoFactorAuthentication` feature with `confirm` + `confirmPassword` (`config/fortify.php`). Settings → Two-Factor Authentication shows a QR code for any TOTP app (Google Authenticator, 1Password, Authy). Enabling it requires confirming a valid code first, and recovery codes are issued. The secret and recovery codes are encrypted at rest with `APP_KEY`. On login, `/two-factor-challenge` asks for a code or a recovery code, and Fortify rate-limits that endpoint.                                                                                                                                                                                                                                                      |
| Add a miner                                       | `MinerController@store` + `StoreMinerRequest`. `user_id` is not fillable. The owner always comes from the session, never from input (there's a test for this).                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                  |
| Change pool, **own miners only**                  | `PATCH /miners/{miner}/pool`. `UpdateMinerPoolRequest::authorize()` calls `MinerPolicy::update`, which returns **403 before validation runs**.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                  |
| Pool URL validation                               | `App\Rules\StratumUrl` parses the URL and accepts only `stratum+tcp` / `stratum+ssl`, a valid hostname or IP, and a port from 1–65535. It rejects credentials, path, query and whitespace.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                      |
| Rate limit                                        | Named limiter `pool-updates`, 10 per minute **per user** (`RateLimitServiceProvider`). It's registered in a provider so that `route:cache` can't drop it.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                       |
| Audit log                                         | `pool_change_logs` stores user, miner, old value, new value, IP, user agent and `created_at` (UTC; the UI shows Asia/Dubai time). It's written **in the same transaction** as the update, under `lockForUpdate`, so the old value is accurate. No row is written if nothing changed. The model throws on update and delete. In production the app's DB user should also be denied `UPDATE`/`DELETE` on this table.                                                                                                                                                                                                                                                                                                                              |
| **Upload: a PHP file renamed to .jpg never runs** | Four independent layers: **(1)** `UpdateAvatarRequest` checks the content-sniffed MIME (`image`, `mimes`), the extension allow-list, a 2 MB size cap and dimension limits, so a PHP file renamed to `.jpg` gets a 422. **(2)** `AvatarProcessor` decodes the image with GD, redraws it on a new canvas and writes a **fresh JPEG**, so polyglot payloads, EXIF and GPS data are thrown away. **(3)** The file is saved as `avatars/<uuid>.jpg` on the **private disk** (`storage/app/private`, outside the web root): our name, our extension, no URL. **(4)** It's served only by `AvatarController@show` with a fixed `Content-Type`, `nosniff` and `CSP: default-src 'none'`. Separately, Nginx only ever executes `index.php` (see Part 3). |
| Feature tests                                     | `tests/Feature/MinerPoolTest.php`: cross-user change gives 403 with no DB change and no audit row; guest is redirected; scheme validation with datasets; audit contents; no-op change; immutability; rate limit gives 429 on the 11th request. `tests/Feature/AvatarUploadTest.php`: PHP renamed to `.jpg` is rejected; **a real JPEG with PHP appended is accepted but stored without the payload**; `.php` filename is rejected; SVG is rejected; serving headers; old file is cleaned up.                                                                                                                                                                                                                                                    |

## Part 2: code review

See **[CODE_REVIEW.md](CODE_REVIEW.md)**: 11 issues in `updatePool()`, 9 in `avatar()`, and the fixed code used in this repo.

## Part 3: Deployment on a fresh Ubuntu server

- **Server:** Ubuntu 24.04 LTS. Sudo user, SSH keys only (`PermitRootLogin no`), `unattended-upgrades`,
  `fail2ban`. Install `nginx`, `php8.3-fpm` (+ `mysql`, `mbstring`, `xml`, `gd`, `intl`, `zip`, `bcmath`),
  `mysql-server` (bound to `127.0.0.1`), `composer`, `certbot`.
- **Firewall:** `ufw default deny incoming`, allow `OpenSSH` (ideally only from a VPN/office IP) and
  `Nginx Full`.
- **App:** code owned by a `deploy` user; only `storage/` and `bootstrap/cache/` writable by `www-data`.
  `APP_ENV=production`, `APP_DEBUG=false`, a DB user limited to this schema with no `UPDATE`/`DELETE` on
  `pool_change_logs`. `composer install --no-dev -o`, `npm ci && npm run build`, `migrate --force`, `optimize`.
- **Web server:** [`deploy/nginx/mm-miners.conf`](deploy/nginx/mm-miners.conf): the root is `public/`, and
  **only `/index.php` is passed to PHP-FPM**. Every other `*.php` path returns 404, so an uploaded script
  can never run.
- **SSL:** `certbot --nginx` (HTTP→HTTPS redirect and automatic renewal), with HSTS enabled.

**Backups someone with web-server access can't read or delete** ([`deploy/backup/`](deploy/backup/)):

- **Can't read:** dumps are encrypted on the server with an `age` **public** key; the private key is kept
  offline. The script and its credentials are `root:root 0600` and run from a root systemd timer, so
  `www-data` can't read them.
- **Can't delete:** the S3 bucket has **Versioning + Object Lock (compliance mode, 30 days)**, and the
  server's IAM user may only `s3:PutObject`
  ([policy](deploy/backup/s3-backup-writer-policy.json)), with no Get, List or Delete. Even root on the
  server can only add backups, never read, overwrite or delete them.
- `APP_KEY` is stored offline as well (2FA secrets can't be decrypted without it), and restores are
  tested monthly.

## Part 4: AI workflow

**Tool:** Claude (Anthropic) in the claude.ai app. Claude drafted most of the code, tests and docs; I set up
the project, applied the work one commit at a time, ran every check, reviewed each diff, and made every
commit and PR.

**Where the AI got it wrong:** to capture an installer error, Claude suggested
`laravel new … 2>&1 | tee laravel-new.log`. Piping the output made the CLI non-interactive, so it skipped
every prompt and installed a plain Laravel app **without the starter kit**, while still printing
"Application ready".

**How I caught it:** I didn't trust the success message and ran post-install checks: `php artisan test` ran
**2 tests instead of the kit's 42**, `config/fortify.php` was missing, and there was no `.github/workflows`.
Re-running the installer interactively fixed it.

The project's own checks also caught two issues in AI-written code:

- **`vue-tsc`:** 11 errors in the miners page, all caused by one `placeholder="stratum+ssl://…"` attribute
  whose `//` broke template type-checking. Binding the value from the script fixed it.
- **PHPStan:** in `StratumUrl`, `$port > 65535` could never be true, because `parse_url()` already rejects
  those ports, while `:0` does get through. It's now an explicit 1–65535 check, verified against the URL
  edge cases.

**Takeaway:** a tool printing "success", or code that reads correctly, isn't proof that it works. I check
the result.
