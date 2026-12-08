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

## Part 3: deployment on a fresh Ubuntu server

**Base (Ubuntu 24.04 LTS).** Create a sudo user and set SSH to keys only (`PermitRootLogin no`, `PasswordAuthentication no`). Enable `unattended-upgrades` and install `fail2ban`.
`apt install nginx mysql-server php8.3-fpm php8.3-{mysql,mbstring,xml,curl,zip,gd,intl,bcmath} composer certbot python3-certbot-nginx`.

**Firewall.** `ufw default deny incoming && ufw allow OpenSSH && ufw allow 'Nginx Full' && ufw enable`. Ideally restrict SSH to the office or VPN IP. MySQL listens on `127.0.0.1` only.

**App.** Code goes in `/var/www/mm-miners`, owned by a `deploy` user. Only `storage/` and `bootstrap/cache/` are writable by `www-data`. In `.env`: `APP_ENV=production`, `APP_DEBUG=false`, and a DB user limited to this schema (with no `UPDATE`/`DELETE` on `pool_change_logs`). Then run `composer install --no-dev -o`, `npm ci && npm run build`, `php artisan migrate --force` and `php artisan optimize`.

**Web server + PHP.** Use [`deploy/nginx/mm-miners.conf`](deploy/nginx/mm-miners.conf). The root is `public/`, and **only `/index.php` is passed to PHP-FPM**. Any other `*.php` path returns 404, so an uploaded script can't run even if one got into the web root. In `php.ini`, set `expose_php=Off` and `upload_max_filesize=4M`, and keep FPM's default `security.limit_extensions=.php`.

**SSL.** Run `certbot --nginx -d miners.example.com`. It sets up an HTTP→HTTPS redirect and automatic renewal through the systemd timer. HSTS is enabled in the Nginx config.

**Backups that someone with web-server access can't read or delete.**

1. **Can't read:** dumps are encrypted _on the server_ with an [`age`](https://age-encryption.org) **public** key. The private key is kept offline (in a password manager or on a hardware key), so the server never holds anything that can decrypt a backup. The script, its credentials and the read-only `mysqldump` user's `my.cnf` live in `/etc/mm-backup`, owned by `root:root` with mode `0600`, so `www-data` can't read them. The script runs as root from a systemd timer ([`deploy/backup/`](deploy/backup/)).
2. **Can't delete:** an S3 bucket, ideally in a separate AWS account, with **Versioning + Object Lock in COMPLIANCE mode** (default retention 30 days). The server's IAM user has **only `s3:PutObject`** on `prod/*` ([policy](deploy/backup/s3-backup-writer-policy.json)), with no Get, List or Delete. Even with root on the server, an attacker can add new objects but can't read, overwrite or delete existing ones, and in compliance mode nobody can delete them before retention expires. A lifecycle rule expires old versions after retention to control cost.
3. `APP_KEY` is stored separately, offline. Without it, the 2FA secrets in a restored database can't be decrypted. A test restore is done monthly.

## Part 4: AI workflow

**Tool:** Claude (Anthropic) in the claude.ai app. Claude drafted most of the code, tests and docs as a
file overlay. I set up the project, applied the overlay one commit at a time, ran every check, reviewed
each diff, and made every commit and PR myself.

**Where the AI got it wrong: a "successful" install that wasn't.**
When `laravel new` failed earlier, Claude suggested re-running it as
`laravel new mining-fleet-manager --php 2>&1 | tee ~/laravel-new.log` to capture the error.
Piping the output means the CLI isn't attached to a terminal, so it ran non-interactively: it skipped
every prompt and installed a plain Laravel app **without the Vue starter kit**, then still printed
"Application ready". Nothing looked wrong.

**How I caught it:** I didn't trust the success message. I ran a set of post-install checks and the
results didn't match what the starter kit should produce: `php artisan test` ran **2 tests instead of
the kit's 42**, `config/fortify.php` didn't exist, and there was no `.github/workflows`. I re-ran the
installer interactively, and the same checks then showed 42 passing tests and 2FA already enabled.

**Other things the checks caught in AI-written code:**

- `vue-tsc` failed with 11 errors in the miners page. They were caused by a single
  `placeholder="stratum+ssl://…"` attribute, whose `//` threw off the template type-checking for the
  rest of the file. Binding the value from the script fixed it.
- PHPStan flagged the port check in the `StratumUrl` rule: `$port > 65535` can never be true, because
  `parse_url()` already returns `false` for those ports. The other half of the check, rejecting
  `:0`, does matter, because `parse_url()` returns `0` for it. I rewrote it as an explicit 1–65535 check
  and re-ran the URL edge cases.
- AI-written files (PHP, Vue and Markdown) didn't match the project's formatters (Pint, `vp check`),
  and CI failed on the first docs PR until I ran the formatters.
- `gh pr create --fill` gave a PR with an empty description. I noticed that and added a proper one.

**Takeaway:** AI output that looks finished still has to pass the same checks as anything else. A tool
printing "success", or code that reads correctly, is not the same as working. I verify the result.
