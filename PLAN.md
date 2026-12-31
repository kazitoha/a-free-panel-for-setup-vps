# VPS Panel — Plan & Progress

**Repo:** `git@github.com:kazitoha/a-free-panel-for-setup-vps.git`
**Live:** https://panel.smaitbd.com/admin
**Last updated:** 2026-12-31

---

## 1. Purpose

A self-hosted control panel for the VPS `103.159.2.229` (hostname `triosagro.com`).
Target features: site uptime monitoring, SSL expiry, server stats, domain/DNS management,
mail management, cron, backups, deploy — all from one Laravel GUI.

> This repo is now the **working repo for the panel**. Do not do this work inside
> `school_management_system`; that app is a different product.

---

## 2. Live deployment

| Item | Value |
|---|---|
| Panel URL | https://panel.smaitbd.com/admin |
| Server | `103.159.2.229` (Ubuntu 24.04, 4 vCPU, 8 GB RAM) |
| App path | `/var/www/panel.smaitbd.com` |
| Stack | Laravel 13.45 + Filament 5.12 + PHP 8.4 |
| Database | MySQL `vps_panel` (user `vps_panel`) |
| Web server | Caddy (on-demand TLS for the panel host) |
| Scheduler | `www-data` crontab, every minute: `php artisan schedule:run` |
| Admin login | `admin@smaitbd.com` — password is **not** in this repo (see `/root/panel-admin-credentials.txt` on the VPS) |

### TLS note

`panel.smaitbd.com` uses Caddy's on-demand TLS. The cert permission endpoint must allow it:

```
/var/www/default/caddy-check-domain.php
→ in_array($domain, ['mail.smaitbd.com', 'panel.smaitbd.com'], true)
```

If that file is ever replaced/redeployed, panel TLS renewal can break.

---

## 3. Current architecture

Laravel 13 + Filament 5 panel. 27 console commands, 25 models, 50+ services,
16 Filament pages, 6 resources, 5 dashboard widgets, 7 REST endpoints for
peer-to-peer connect.

```
app/
├── Console/Commands/                  # 27 commands (artisan namespace `panel:`, `sites:`, ...)
│   ├── Monitoring:   CheckSites, CheckServer, CheckPanelUpdate, PruneSiteChecks, PruneActivityLog
│   ├── Updates:      CheckPackageUpdates, RunPackageUpdates, RunPanelUpdate, SendPanelHeartbeat
│   ├── Backups:      RunLocalBackups, RunGoogleDriveBackups, RunBackupRestores, VerifyBackups,
│   │                 PruneGoogleDriveBackups
│   ├── Domains:      RunDomainSchedulers, RunDomainWorkers, RunDomainDeploys, ApplyCaddyChanges
│   ├── Services:     RunServiceActions, CheckFirewall, ApplyConnectSync
│   ├── Ops:          InstallPanel, RunComponentInstalls, ScanDisk, AllowPanelIp,
│   │                 ConfigurePhpMyAdmin*, RefreshMailQueue, RetryAlertDeliveries,
│   │                 RefreshSystemSchedules
├── Filament/
│   ├── Pages/          16 pages: FileManager, ManageDatabases, Connect, ManageSettings,
│   │                   ManageUpdates, ManageMail, ManagePhpVersions, ManagePorts, ManageBackups,
│   │                   ManageConfig, ManageServices, ManageCache, SecuritySettings, LogViewer,
│   │                   Health, Setup, SystemSchedules
│   ├── Resources/      Sites, Domains, Incidents, ScheduledTasks, Users, ActivityLogs
│   ├── Auth/Login.php  custom login (login throttling)
│   └── Widgets/        ServerStats, SitesOverview, SiteResponseTrend, NeedsAttention, HeartbeatStatus
├── Http/Controllers/   ConnectPeerController (peer REST API), GoogleDriveOAuth,
│                       LocalBackupDownload, PhpMyAdminSignon
├── Livewire/           DomainDnsPanel, BackgroundQueueIndicator
├── Models/             Site, SiteCheck, Domain, DomainDeploy, Incident, AlertChannel, AlertDelivery,
│                       Setting, ScheduledTask, LocalBackup, GoogleDriveBackup, BackupRestore,
│                       ServerStatHistory, ServiceAction, PackageUpdate, PanelUpdateRun, PanelMeta,
│                       ConnectInvite, ConnectPeer, ComponentInstall, CaddyConfigChange,
│                       FirewallRuleChange, ActivityLog, User
├── Observers/          Domain, Site, ScheduledTask
├── Policies/           Site, Domain, Incident, ScheduledTask, User, ActivityLog (admin vs operator)
├── Rules/              ValidCronExpression, ValidIpOrCidr
├── Services/
│   ├── Monitoring/     SiteChecker, ServerStats, ServerHistory, UptimeHistory, Heartbeat, DiskUsage
│   ├── Alerting/       AlertService, AlertSettings + Telegram/Slack/Discord/Email/Webhook senders
│   ├── Domains/        DomainManager, DomainProvisioner, DomainDeployer, DomainRuntime, DomainSyncer
│   ├── Dns/            PowerDnsClient, CloudflareClient, DnsProviderClient (contract)
│   ├── Hosting/        CaddyAgent, CaddyConfig, PhpMyAdminCaddy, PhpMyAdminSso
│   ├── Backups/        LocalBackupManager, BackupRestoreManager, BackupVerifier,
│   │                   GoogleDriveBackupRunner, GoogleDrive, DatabaseDumper, DatabaseBackupTargets
│   ├── Databases/      DatabaseManager, DatabaseInspector (read-only panel_ro)
│   ├── Mail/           MailuClient
│   ├── Security/       FirewallAgent, FirewallManager, PanelSecurity
│   ├── Files/          FileManager, LogViewer
│   ├── Operations/     ProcessRunner, PackageUpdates, PanelUpdater, PanelUpdateAgent, ServerSetup,
│   │                   SetupAgent, ServiceAgent, ServiceActionRunner, BackgroundQueue,
│   │                   ScheduledTaskRunner, SystemSchedule
│   ├── Support/        ActivityLogger, PanelGlobalSearchProvider, CacheManager
│   │   └── Scheduling/ RegistersDbScheduledTasks
│   └── Connect/        ConnectManager, ConnectSyncManager, PeerClient, SyncthingClient, ...
└── Providers/          AppServiceProvider, Filament/AdminPanelProvider

config/panel.php           all panel paths, agents, integrations (env-driven, secrets stay server-side)
routes/console.php         25+ scheduled entries (every-minute workers + daily prunes) + DB cron tasks
routes/api.php             connect peer endpoints (handshake, approve, state, sync, retry, disconnect)
deploy/                    install.sh + 7 sudoers-locked root agents:
                           panel-upgrade (apt allowlist), panel-firewall (UFW), panel-caddy (Caddy
                           drafts), panel-service (reload/restart/crontab/Mailu queue), panel-setup
                           (optional components), panel-connect (Syncthing), panel-update (self-update)
tests/                     60+ feature tests (SQLite :memory:), ~10.8k lines
```

---

## 4. Done

### Phase 1 — Scaffold ✅
- Laravel 13.45 project created
- MySQL DB/user (`vps_panel`), `.env` configured (production)
- Filament 5.12 installed, admin user created
- `User` implements `FilamentUser` (`canAccessPanel`)
- `/` redirects to `/admin`
- Caddy vhost + Let's Encrypt cert
- Feature test: dashboard + sites pages return 200

### Phase 2 — Read-only monitoring ✅
- `sites` table + `Site` model
- 12 sites seeded (main apps + tenant domains + mail + panel)
- `SiteChecker` — HTTP status, response time, TLS expiry
- `ServerStats` — load, CPU cores, RAM, disk, uptime, PHP version, service states
- `sites:check` artisan command
- Scheduler every minute via `www-data` crontab
- Dashboard widgets: Server Stats + Sites Overview (auto-refresh)
- Sites resource page (`/admin/sites`) with status badges, SSL days, Check now action, inline Active toggle
  (turning a site off pauses checks and auto-closes its open incidents)

### Phase 8.5 — One-command installer ✅
- `deploy/install.sh` — fresh Ubuntu/Debian → running panel: PHP + FPM, Composer, Node (only
  when assets change), Caddy + auto TLS, SQLite database, admin user, cron, sudoers helpers,
  UFW 80/443, FPM hardening, health check, credentials file
- Interactive prompts with unattended flags (`--domain`, `--email`, `--admin-email`,
  `--no-tls`, `--yes`, …) and DNS/port/OS preflight checks
- Idempotent: re-running upgrades the code and keeps `.env`, DB and admin password
- IP mode: without a domain it serves `http://<public-ip>:8080` (no TLS, UFW opens
  only that port, `--allow-from` restricts the source, `--port` changes it)
- Optional components on fresh installs (off on upgrades unless `--with-*`):
  MySQL + `panel_ro` read-only user + `DB_READONLY_*`, phpMyAdmin behind basic
  auth at `/phpmyadmin` (TLS) or `:8081` (IP), fail2ban sshd jail
- Credentials: `/root/panel-db-readonly.txt`, `/root/phpmyadmin-credentials.txt`
- `php artisan panel:install` creates the SQLite file, migrates and makes the first admin
  (covered by `tests/Feature/PanelInstallCommandTest.php`)

### VPS ops done earlier (outside this repo)
- Mailu 2.0.38 installed (`mail.smaitbd.com`), DKIM/DMARC/SPF, Let's Encrypt
- PowerDNS schema fixed, DKIM record published
- fail2ban configured (SSH jail, ufw action)
- PostgreSQL/Odoo leftovers removed
- logrotate fixed, saslauthd disabled
- `laravel-13 auto_tls` mail bug fixed in `smaitbd.com` app (one-line, in school app repo — not here)

---

## 5. Pending roadmap

### Phase 3 — Alerting ✅
- [x] `alert_channels` table (Telegram / email, encrypted config)
- [x] `incidents` table (down → resolved history, severity, notifications)
- [x] Notify on: site down, site recovered, SSL ≤ 21/7 days, disk > 85%, service down
- [x] Quiet hours / cooldown to avoid spam (repeat + quiet hours settings)
- [x] Settings page (`/admin/settings`) for bot token + chat id, email, thresholds
- [x] Incidents page (`/admin/incidents`) with filters + resolve action

**Owner action:** open **/admin/settings**, paste the Telegram **Bot Token** + **Chat ID**,
enable the channel, then press **Save & send test**.

### Phase 3.5 — Package updates ✅
- [x] `/admin/updates` page: upgradable packages (cache) + upgrade history
- [x] Restricted root agent `panel-upgrade` (deploy/): sudo-locked, package allowlist
  (`/etc/panel-upgrade.allowlist`), syslog audit — never a raw root shell
- [x] FPM-safe flow: web only writes `requested` rows; `updates:run` (CLI scheduler)
  executes them within a minute; `updates:check` caches `apt list --upgradable` every 15 min
- [x] `package_updates` audit table (requested_by, status, exit code, output)
- [x] MySQL (`mysql-server*`, `mysql-client*`, `mysql-common`) and PHP (`php8.4-*`,
  `php-common`) in the default allowlist; the page marks packages it may not touch
- [x] phpMyAdmin tarball updates without apt: `panel-upgrade phpmyadmin <version>`
  reads phpmyadmin.net, verifies the published SHA-256, keeps `config.inc.php`,
  swaps the directory, reloads php-fpm, keeps `phpmyadmin.bak.<stamp>` backups
- [x] "Update everything" queues every updatable row at once

### Phase 3.6 — Disk analysis ✅
- [x] `/admin/disk`: used/free/total/inodes, per-directory usage bars, largest directories and files >25 MB
- [x] `disk:scan` (CLI) caches a snapshot; scheduler refreshes every 5 min when stale (30 min) or requested
- [x] FPM-safe: web only reads the cache and sets a scan-request flag
- [x] Safe cleanup actions: Laravel log, compiled views, application cache (no site/DB/Docker data)

### Phase 3.7 — Database (read-only) ✅
- [x] `/admin/database`: MySQL status metrics, top tables by size, slow queries, process list
- [x] `/admin/database/browse`: drill down databases → tables → first 50 rows (read-only)
- [x] `DatabaseInspector` uses the `mysql_readonly` connection (`panel_ro`: SELECT, SHOW VIEW,
  PROCESS; SELECT on `mysql.slow_log`); identifiers validated via information_schema + backtick-escaped
- [x] Credentials live in the server `.env` (`DB_READONLY_USERNAME/PASSWORD`), never in GitHub
- [x] Slow query list appears once `log_output` includes TABLE (panel shows the exact SET GLOBAL lines)

### Phase 4 — Security
- [ ] 2FA for panel login (Filament plugin)
- [x] IP allowlist for `/admin` (`/admin/security`, `php artisan panel:allow-ip`, recovery via CLI)
- [x] Login throttling: short window + longer per-IP lockout (`PanelSecurity`, custom Filament login page)
- [x] Audit log of actions (`/admin/activity`): auth, files, backups, Caddy, firewall, updates, PHP, tasks, sites, incidents, settings — actor + IP + user agent, 90-day retention
- [x] Role separation: `admin` (full) vs `operator` (read-only monitoring), `/admin/users`, policies on sites/incidents/tasks/users
- [ ] Stronger admin password rotation

### Phase 5 — Sites, Domains & DNS write management ✅ (2026-12-27/31)
- [x] `/admin/domains`: create/edit domains with hosting runtime + deploy fields, provisioning pipeline (`DomainProvisioner` → `domain_deploys` history)
- [x] Caddy site blocks via queued changes (`caddy_config_changes` drafts → `caddy:apply` → restricted `panel-caddy` agent; panel never writes /etc directly)
- [x] PowerDNS API integration (`PowerDnsClient`, loopback API) + Cloudflare fallback per-domain encrypted token (`CloudflareClient`)
- [x] **Write agents** with command whitelist + sudoers lock (panel-caddy, panel-firewall, panel-setup, panel-connect, panel-update) — never a raw root shell

### Phase 6 — Mail management ✅ (2026-12-27)
- [x] Mailu REST API integration (`MailuClient`, `MAILU_API_*` in server .env)
- [x] `/admin/mail`: domains, mailboxes, aliases, quota, password reset
- [x] Queue status + refresh (`mail:queue` scheduler command)
- [x] Auto-connect flow when Mailu is installed on the panel host (`ConnectMailu`)

### Phase 7 — Cron / Backup / Deploy
- [x] Panel scheduler (`/admin/scheduler`): DB tasks with cron expression/timezone, enable toggle, run-now, last status/output — executes as `www-data` through `schedule:run`
- [x] System cron snapshot (`/admin/system-schedules`): /etc/crontab, /etc/cron.d, user crontabs, systemd timers — read-only, CLI-scheduled (`system:schedules`)
- [x] Local DB + file backups (`local_backups`, download/delete, retention `backups:prune`)
- [x] Google Drive backups (OAuth flow, upload, prune, restore verification)
- [x] Backup restore + verification (`backups:restore`, `backups:verify` weekly + per-row)
- [ ] Backups to S3/Backblaze (beyond Google Drive)
- [x] Per-domain deploy pipeline (`domains:deploy` runs the queued deploy command, `domain_deploys` history)
- [ ] Deploy rollback button

### Phase 7.5 — Reliability ✅
- [x] Scheduler heartbeat (`panel:heartbeat`, every 5 min): detects monitoring gaps, opens `panel:scheduler` incident and notifies when it resumes
- [x] Daily "panel is alive" summary (Telegram/email) at a configurable time; manual send from Alert settings; dashboard widget
- [x] Alert delivery history + retry (`alert_deliveries`, `alerts:retry` every minute, 3 attempts with 1/5/15 min backoff, muted deliveries recorded)
- [x] Maintenance window (`/admin/settings`): silences Telegram/email while incidents keep being recorded
- [x] Site uptime history (`site_checks`): per-check rows, 24h/7d uptime %, avg response, flapping count, history modal with sparkline, 14-day retention (`checks:prune`)
- [x] Backup restore verification (`backups:verify`, weekly + per-row button): downloads the stored dump; SQLite integrity + table count, MySQL scratch restore when the panel user may create a database, otherwise archive/structure check with source table-count comparison; failures raise a `backup` incident

### Phase 8 — Hardening backlog
- [ ] Disable unused PHP 7.4 / 8.1 / 8.3 FPM
- [ ] Disable `httpd` + `pure-ftpd` leftovers
- [ ] Remove `/www` empty dirs + `baota_net`
- [ ] Resolve `firewalld` vs `ufw` coexistence
- [ ] Set PTR/rDNS for `103.159.2.229` → `mail.smaitbd.com`
- [ ] Add unbound (DNSSEC + RBL) for Mailu
- [ ] Automated backups (Mailu `/mailu`, panel DB, app DBs)
- [ ] fail2ban jail for mail ports (DOCKER-USER + ipset)

---

## 6. Notes / constraints

- **Working agreement (2026-12-02):** every change is committed + pushed to GitHub and then
  deployed with `ssh root@103.159.2.229 panel-deploy`. No local-only commits; verify the
  panel returns 200 and the VPS commit matches `origin/main`.
- `.env` is **not** committed (DB password, APP_KEY). Recreate it on a new machine.
- Filament compiled assets are gitignored. After deploy run:
  `php artisan filament:assets`
- Tests use SQLite `:memory:` (see `phpunit.xml`) — they never touch production DB.
- `SiteSeeder` contains production absolute paths (`/var/www/...`). Adjust for local dev.
- The old, more complete panel project is preserved in branch **`legacy-panel`**
  (commit `752bd60`). `main` was force-replaced with this monitoring panel.
- The app runs on PHP 8.4 FPM; Caddy block uses `php8.4-fpm.sock`.
- Panel mail goes through Mailu on `127.0.0.1:25` (trusted Docker subnet, no auth).
  `MAIL_AUTO_TLS=false` is required because Mailu advertises STARTTLS with the
  `mail.smaitbd.com` certificate on localhost; `config/mail.php` exposes `MAIL_AUTO_TLS`.
  `MAIL_FROM_ADDRESS=no-reply@smaitbd.com`.
- PHP-FPM disables `shell_exec`/`exec`, so the dashboard reads service states from the
  `server.services` cache. The `server:check` scheduler (CLI) refreshes it every 5 minutes.
  Any new code path that shells out must follow the same pattern.
- Root actions go through narrow, sudoers-locked helpers: `panel-upgrade` for
  allowlisted package updates and `panel-firewall` for validated UFW rules.
  The web app never gets a general root shell. Install/verify steps:
  `deploy/README.md`.

---

## 7. Run locally

```bash
composer install
cp .env.example .env
php artisan key:generate

# either use SQLite for quick dev:
# DB_CONNECTION=sqlite  (and create database/database.sqlite)

php artisan migrate --seed
php artisan filament:assets
php artisan serve
```

---

## 8. Next session — start here

1. Read this file.
2. Work in **this repo** (`a-free-panel-for-setup-vps`), not `school_management_system`.
3. **Design reorganization (2026-12-31):** Phase A, B, C and E are done.
   - Services live in domain namespaces: `Monitoring/`, `Alerting/`, `Domains/`, `Dns/` (+ `DnsProviderClient`
     contract implemented by PowerDNS & Cloudflare), `Hosting/`, `Backups/`, `Databases/`, `Mail/`,
     `Security/`, `Files/`, `Operations/`, `Support/` (+ `Support/Scheduling/RegistersDbScheduledTasks`).
   - `routes/console.php` is grouped by domain; DB cron-task registration lives in
     `App\Services\Support\Scheduling\RegistersDbScheduledTasks`.
   - **Phase D done (2026-12-31):** the three large Filament pages are now thin compositions of
     concern traits in `app/Filament/Pages/Concerns/`:
     `FileManager` (8 traits: browser, editor, creation, selection, transfers, renames/deletes,
     archives, trash), `ManageDatabases` (3 traits: instances, users, read-only table explorer),
     `Connect` (2 traits: pairing actions, status presentation). Behavior unchanged, all tests green.
   - Design reorganization is **complete** (A–E).
4. Before any write-action feature, keep the agent pattern: queue from web, CLI scheduler
   executes through the sudoers-locked helper. Never give the web app a root shell.

---

## 9. Session log

| Date | What |
|---|---|
| 2026-12-02 | Panel scaffold + Phase 2 monitoring built on VPS; force-pushed to `main`; repo cloned to Desktop; `PLAN.md` added |
| 2026-12-02 | VPS app connected to GitHub; `/usr/local/bin/panel-deploy` added for pull-based deploys |
| 2026-12-02 | Working agreement: every change is pushed to GitHub and deployed via `panel-deploy` |
| 2026-12-02 | Phase 3 alerting: encrypted channels, incidents, Telegram/email, cooldown + quiet hours, `/admin/settings`, `/admin/incidents` |
| 2026-12-02 | Fix dashboard 500 under FPM (`shell_exec` disabled): service states cached by `server:check` |
| 2026-12-02 | Email alerts wired to Mailu (`127.0.0.1:25`, no auth, `MAIL_AUTO_TLS=false`); test delivered to Gmail |
| 2026-12-02 | Sites list: inline Active toggle; deactivating pauses checks and silently closes open incidents |
| 2026-12-02 | Disk analysis page + `disk:scan` cache (FPM-safe) with safe cleanup actions |
| 2026-12-02 | Panel scheduler (`/admin/scheduler`): DB-driven cron tasks, run-now, output/status, www-data |
| 2026-12-02 | Package updates: `/admin/updates`, `updates:check`/`updates:run` scheduler commands, allowlisted `panel-upgrade` root agent |
| 2026-12-12 | Security phase: audit log (`/admin/activity`, `activity:prune`), IP allowlist (`/admin/security`, `panel:allow-ip`), login throttle + lockout, admin/operator roles with policies and `/admin/users` |
| 2026-12-12 | Reliability phase: scheduler heartbeat + daily alive summary, alert delivery history/retry, maintenance window, site uptime history with sparkline, backup restore verification (`backups:verify`) |
| 2026-12-27 → 12-31 | Big build wave (see migrations): domains + DNS providers (PowerDNS/Cloudflare), local + Google Drive backups with restore/verify, connect peer pairing (Syncthing), Mailu management, file manager, php versions, ports, services, config editor, setup wizard |
| 2026-12-31 | Design reorganization **Phase A**: PLAN.md architecture + roadmap rewritten to match the codebase; Phase B–E queued (services namespaces → scheduler → Filament concerns → DNS contract) |
| 2026-12-31 | Phase B done: all flat services moved into domain namespaces (Databases, Mail, Dns, Security, Monitoring, Hosting, Domains, Files, Backups, Operations, Support); imports, tests and Blade FQCN refs updated; 446 tests green throughout |
| 2026-12-31 | Phase C done: `routes/console.php` grouped by domain, DB-task registration extracted to `RegistersDbScheduledTasks`; `schedule:list` set unchanged |
| 2026-12-31 | Phase E done: `App\Services\Dns\DnsProviderClient` contract (configured + findZone) implemented by PowerDNS and Cloudflare clients; Phase D (Filament page traits) deferred until the parallel UI tab work settles |
| 2026-12-31 | Phase D done: `FileManager`, `ManageDatabases`, `Connect` split into concern traits under `app/Filament/Pages/Concerns/` (13 traits; pages now 59–82 lines each, method sets identical, 446 tests green). Design reorganization A–E complete |

---

## 10. Deploy (GitHub → VPS)

`/var/www/panel.smaitbd.com` is a git clone of this repo (`origin` = GitHub,
branch `main`). Root holds the GitHub SSH key, so the server pulls as root and
then hands files back to `www-data`.

Push from local, then on the VPS run:

```bash
ssh root@103.159.2.229 panel-deploy
```

`/usr/local/bin/panel-deploy` is idempotent and does:

1. `git fetch` + `git merge --ff-only origin/main`
2. `composer install --no-dev --optimize-autoloader`
3. `php artisan migrate --force`
4. `php artisan filament:assets`
5. `php artisan optimize:clear && php artisan optimize`
6. `chown` app files to `www-data` (`.git` stays `root:root`)
7. `systemctl reload php8.4-fpm`

With no new commits it just rebuilds caches and exits.
