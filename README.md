# VPS Panel

A self-hosted Laravel + Filament control panel for an Ubuntu/Debian VPS. It gives you one place to monitor sites and SSL, get alerts, manage servers, inspect databases, update packages, edit Caddy config, manage files, and keep an audit trail — without giving the web app a general root shell.

- **Live example:** https://panel.smaitbd.com/admin
- **Detailed deployment / helper reference:** [deploy/README.md](deploy/README.md)

## Features

- **Monitoring** — HTTP/TCP checks (custom method, headers, body, expected status, keyword rules, slow-response threshold), response time, SSL expiry, dashboard CPU/memory/disk/response trend charts, uptime history (24h/7d), server CPU/RAM/disk/service stats, disk usage analysis, log viewer, health checks, scheduler heartbeat and daily "panel is alive" summary.
- **Alerting** — Telegram, email, Slack, Discord and generic webhook channels, incident history, cooldown and quiet hours, maintenance window, alert delivery history with automatic retry.
- **Sites & Incidents** — add sites to monitor, pause/resume checks, run a check on demand, review and resolve incidents.
- **Domains** — add domains served by Caddy (Laravel, PHP, static HTML or reverse proxy), choose the document root and PHP version; changes are queued, validated and applied by the restricted helper.
- **Server tools** — File manager (upload, extract zip, edit, copy/move, trash/restore), Caddy web-server config editor with validation/backup/rollback, read-only MySQL database inspector and browser, firewall & ports page.
- **Mail** — Mailu domains, mailboxes, aliases, DKIM/SPF/DMARC record display and postfix queue snapshot via the Mailu REST API.
- **Server control** — queued service reload/restart through the restricted `panel-service` helper, read-only host cron/systemd timer viewer, and Caddy reload/TLS action.
- **Maintenance** — allowlisted package updates, PHP series installs, database/file backups with restore verification, one-click local restore with safety snapshot (Google Drive optional), DB-driven scheduled tasks that run as `www-data`.
- **Security** — admin/operator roles, per-user access, IP allowlist for `/admin`, login throttling + per-IP lockout, audit/activity log with retention.
- **Hardened by design** — PHP-FPM runs with command execution disabled; root actions go through narrow, sudoers-locked helpers (`panel-upgrade`, `panel-firewall`, `panel-caddy`); the scheduler runs from CLI cron as `www-data`.

## Requirements

- **OS:** Ubuntu 24.04 / 22.04 or Debian (64-bit)
- **Access:** root shell (SSH)
- **Resources:** ~1 GB+ RAM is workable; 2 GB+ recommended. At least 2 GB free disk.
- **Domain:** a hostname such as `panel.example.com` with its **A record pointing to the server IP before you run the installer** (needed for the Let's Encrypt certificate)
- **Firewall:** ports `80` and `443` open at your VPS provider

## Install — fresh VPS, one command

Log in as root and run:

```bash
curl -fsSL https://raw.githubusercontent.com/kazitoha/a-free-panel-for-setup-vps/main/deploy/install.sh | sudo bash
```

If your terminal cannot show the prompts, download the script first and run it:

```bash
curl -fsSL https://raw.githubusercontent.com/kazitoha/a-free-panel-for-setup-vps/main/deploy/install.sh -o install.sh
sudo bash install.sh
```

The installer asks for:

1. **Panel domain** (blank = serve over plain HTTP on `http://<server-ip>:8080` instead)
2. **Email for Let's Encrypt notices**
3. **Admin login email**, **password** (blank = generated), and **display name**

Then it installs and starts everything:

- PHP 8.4 (or 8.3+) with FPM and required extensions (`mbstring`, `xml`, `curl`, `zip`, `sqlite3`, `mysql`, `intl`, `bcmath`, `gd`)
- Composer, Node.js (only when front-end assets need building), and Caddy with automatic HTTPS
- The panel in `/var/www/panel` with a generated `.env` and **SQLite** database
- Migrations and the first admin account (`php artisan panel:install`)
- Caddy site config and PHP-FPM hardening (process execution disabled in FPM; kept for the CLI scheduler)
- `www-data` cron entry for `php artisan schedule:run` every minute
- Restricted helpers `/usr/local/bin/panel-upgrade`, `/usr/local/bin/panel-firewall`, `/usr/local/bin/panel-caddy` with their sudoers rules
- UFW rules for `80`/`443` when UFW is already active (SSH is never touched)

### Optional components (enabled by default on fresh installs)

- **MySQL** — installs `mysql-server`, creates a read-only `panel_ro` user (`SELECT, SHOW VIEW, PROCESS`), and writes `DB_READONLY_*` into `.env` so the Database/Health pages work immediately. Credentials: `/root/panel-db-readonly.txt`.
- **phpMyAdmin 5.2** — `https://<domain>/phpmyadmin/` behind Caddy basic auth, with a full-privilege MySQL user for its login. Credentials: `/root/phpmyadmin-credentials.txt`. In IP mode it listens on plain HTTP (`:8081` by default) — use `--allow-from` or add a domain before leaving it exposed.
- **fail2ban** — sshd jail (5 tries / 10 min → 1 hour ban), using the UFW action when UFW is active.

Opt out with `--no-mysql`, `--no-phpmyadmin`, `--no-fail2ban`. On an existing installation these three stay off unless you pass `--with-*` again, so re-running the installer never adds services you did not ask for.

### Unattended install

```bash
sudo bash install.sh --domain panel.example.com --email me@example.com --yes
```

Lean install without MySQL / phpMyAdmin / fail2ban:

```bash
sudo bash install.sh --domain panel.example.com --yes \
  --no-mysql --no-phpmyadmin --no-fail2ban
```

Useful flags:

| Flag | Purpose |
|---|---|
| `--domain <domain>` | Panel domain (omit for IP mode) |
| `--port <port>` | Port for IP / `--no-tls` mode (default `8080`) |
| `--allow-from <ip/cidr>` | Restrict panel/phpMyAdmin access to your IP when UFW is active |
| `--email <email>` | Let's Encrypt / ACME contact email |
| `--admin-email`, `--admin-password`, `--admin-name` | First admin login details |
| `--timezone <tz>` | `APP_TIMEZONE` (default `UTC`, e.g. `Asia/Dhaka`) |
| `--dir <path>` | Install directory (default `/var/www/panel`) |
| `--php <version>` | Force a PHP series, e.g. `8.4` |
| `--branch <branch>` | Git branch to install (default `main`) |
| `--no-tls` | Serve plain HTTP (local/IP testing) |
| `--with-mysql` / `--no-mysql` | Enable/disable MySQL |
| `--with-phpmyadmin` / `--no-phpmyadmin` | Enable/disable phpMyAdmin |
| `--with-fail2ban` / `--no-fail2ban` | Enable/disable fail2ban |
| `--phpmyadmin-port <port>` | phpMyAdmin port in IP mode (default `8081`) |
| `--reset-password` | Set a new admin password on an existing install |
| `--skip-firewall` | Do not open web ports in UFW |
| `--yes`, `-y` | Accept defaults, no prompts |
| `--non-interactive` | Never prompt; missing values must come from flags |

See `bash install.sh --help` for the full list.

### No domain? IP + port mode

Leave the domain blank (or omit `--domain`). The installer detects the public IP (or you can type `1.2.3.4:9090` at the prompt) and serves the panel over plain HTTP:

```
http://203.0.113.10:8080/admin
```

- Default port is `8080`; change with `--port` (if busy, the next free port is picked automatically)
- No certificate, so `SESSION_SECURE_COOKIE=false`
- UFW opens only that port
- phpMyAdmin (if enabled) uses the next port, `8081` by default
- Restrict access to your own IP with `--allow-from 203.0.113.50`
- Add a domain later by re-running with `--domain`; Caddy then gets a certificate and the panel moves to HTTPS

## After installation

- **Panel URL:** `https://<domain>/admin/login` (or `http://<server-ip>:8080/admin/login` in IP mode)
- **Credentials:** the generated admin password is printed once and saved to `/root/panel-admin-credentials.txt` (mode 600). Delete the file after saving it.
- **Other credential files:** `/root/panel-db-readonly.txt`, `/root/phpmyadmin-credentials.txt`
- **Full log:** `/var/log/panel-install.log`
- **Health checks at the end:** local check plus public HTTPS check; phpMyAdmin should answer `401` (basic auth required)

First steps:

1. Log in and open **Settings → Alert settings** to add Telegram / email alerts, thresholds, quiet hours and maintenance window.
2. Open **Sites** and add the URLs you want to monitor (or run the seeder in a dev setup).
3. If you installed phpMyAdmin, save its credentials and consider restricting access.
4. Optional: configure Google Drive backups in the server `.env` (`GOOGLE_DRIVE_CLIENT_ID`, `GOOGLE_DRIVE_CLIENT_SECRET`, `GOOGLE_DRIVE_FOLDER_ID`).

## Updating the panel

Re-run the same installer command. It updates the code in place and **keeps** the existing `.env`, database and admin password:

```bash
curl -fsSL https://raw.githubusercontent.com/kazitoha/a-free-panel-for-setup-vps/main/deploy/install.sh -o install.sh
sudo bash install.sh --domain panel.example.com --yes
```

Reset the admin password on an existing install:

```bash
sudo bash install.sh --reset-password
```

Re-running with `--with-mysql` / `--with-phpmyadmin` / `--with-fail2ban` adds those components later if needed. A git checkout deployed with a custom flow can also be updated by running `git pull`, `composer install --no-dev --optimize-autoloader`, `npm ci && npm run build`, `php artisan migrate --force`, `php artisan filament:assets`, and `php artisan optimize`.

## Notes & security

- `.env` and secrets are **never committed**. Keep them on the server only.
- Domains added on the **Domains** page are written to `/etc/caddy/panel-domains.caddy` and imported from the main Caddyfile (`import panel-domains.caddy`). Document roots must live under `/var/www` (override with `DOMAIN_ROOTS` in `.env`), and the domain's DNS A record must point at this server before Caddy can issue its certificate.
- The web app runs under PHP-FPM with command execution disabled. Anything that shells out (disk scan, service checks, package updates, firewall/Caddy apply, scheduled tasks) is run by the CLI scheduler as `www-data`; root work goes through the restricted helpers only. See [deploy/README.md](deploy/README.md) for helper installation, verification, audit logs and the maintenance page snippet.
- Uploads through the **File manager** are performed as `www-data`, so the target directory must be writable by `www-data`. By default the File manager exposes `/var/www` and the panel directory; override with `FILE_MANAGER_ROOTS` in `.env`. Protected paths (`FILE_MANAGER_PROTECTED`, e.g. `.env`, `.git`, `vendor`, `node_modules`, SQLite databases) cannot be edited or deleted from the panel.
- Plain HTTP mode is for testing/IP access only — login traffic is unencrypted. Add a domain for HTTPS.
- The installer does not change SSH configuration or enable UFW if it is inactive. If you enable UFW yourself, allow your SSH port first.
- The installer does not create swap. On low-memory VPS instances, add swap before installing.
- Environment variables for tuning upload limits, log paths, retention and throttling are documented in `.env.example`.

## Local development

```bash
composer install
cp .env.example .env
php artisan key:generate

# quick dev database
touch database/database.sqlite   # with DB_CONNECTION=sqlite

php artisan migrate --seed
php artisan filament:assets
npm ci && npm run build
php artisan serve
```

Run tests with:

```bash
php artisan test --compact
```

## Project docs

- [PLAN.md](PLAN.md) — project plan, architecture, phases and progress
- [deploy/README.md](deploy/README.md) — fresh VPS installer details, helpers, phpMyAdmin/PHP installs, maintenance page

## License

MIT
