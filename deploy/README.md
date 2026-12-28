# Panel agent installation (VPS: 103.159.2.229)

## Fresh VPS — one command

Brand-new Ubuntu 24.04/22.04 (or Debian) server, root shell. No domain needed —
this detects the public IP, installs everything without prompting and prints
the one-time admin login:

```bash
curl -fsSL https://raw.githubusercontent.com/kazitoha/a-free-panel-for-setup-vps/main/deploy/install.sh | sudo bash -s -- --yes
```

Piped installs never prompt: the same command without `--yes` also defaults to
IP mode on port 8080, so it cannot hang waiting for input.

Interactive with a domain prompt (download the script first so stdin stays on
your terminal):

```bash
curl -fsSL https://raw.githubusercontent.com/kazitoha/a-free-panel-for-setup-vps/main/deploy/install.sh -o install.sh
sudo bash install.sh
```

Unattended with a domain:

```bash
curl -fsSL https://raw.githubusercontent.com/kazitoha/a-free-panel-for-setup-vps/main/deploy/install.sh | sudo bash -s -- --domain panel.example.com --email me@example.com --yes
```

The interactive installer asks for the panel domain (point its A record at the
server first), the ACME email and the admin login, then installs and starts
everything:

- PHP 8.4 (or 8.3+) + FPM with the panel's extensions
- Composer, Node.js (only when assets must be built) and Caddy with automatic HTTPS
- The app in `/var/www/panel`, `.env` with **SQLite** (`database/database.sqlite`)
- Migrations and the first admin user (`php artisan panel:install`)
- A Caddy site file (`/etc/caddy/panel.caddy`) and PHP-FPM hardening
  (process execution disabled in FPM, kept for the CLI scheduler)
- `www-data` cron entry for `schedule:run`
- The restricted `panel-upgrade` / `panel-firewall` helpers and their sudoers rules
- UFW rules for 80/443 when UFW is already active (SSH is never touched)
- Syncthing installed and running as `panel-syncthing`, with the `panel-connect`
  helper ready for Server Connect folder/database sync

### Optional components (on by default for fresh installs)

- **MySQL** — installs `mysql-server`, creates the `panel_ro` read-only user
  (`SELECT, SHOW VIEW, PROCESS`), writes `DB_READONLY_*` into `.env` so the
  panel's Database/Health pages work immediately. Credentials:
  `/root/panel-db-readonly.txt`.
- **phpMyAdmin 5.2** — at `https://<domain>/phpmyadmin/` (TLS) or
  `http://<ip>:8081/` (no domain). Open it from the panel's Databases page:
  panel admins are signed in automatically with the server's `DB_ADMIN_*`
  MySQL account (credentials: `/root/panel-db-admin.txt`) and the panel
  logout revokes that phpMyAdmin session. There is no separate Caddy basic
  auth password. In IP mode it is plain HTTP, so use `--allow-from` or add a
  domain before leaving it exposed.
- **PowerDNS** — authoritative DNS with its API bound to loopback and a MySQL
  backend; on a fresh install the API takes the next free loopback port after
  the panel/phpMyAdmin ports. In IP mode set `PDNS_DEFAULT_NAMESERVERS` in
  `.env` to your real nameservers before creating zones. UFW opens 53/udp and
  53/tcp when it is active.
- **fail2ban** — sshd jail on the detected SSH port (5 tries / 10 min → 1 h
  ban), using the UFW action only when UFW is active.

- **Mailu** — on fresh installs the installer installs Docker (official repo,
  with a distro-package fallback) and deploys Mailu (`2.0.38` by default) in
  `/mailu` with Roundcube, Dovecot, Postfix, rspamd and Redis, local data
  volumes, Caddy-proxied webmail/admin (`https://mail.<base domain>/`), UFW
  mail ports, and an initial admin account. Credentials and the DNS checklist
  go to `/root/mailu-credentials.txt`; the panel `.env` gets SMTP settings for
  local delivery plus `MAILU_*` via `panel:mailu-connect`. Use
  `--mail-hostname`, `--mail-domain`, `--mail-admin-password`,
  `--mailu-version`, `--mailu-dir` and `--mailu-subnet` to override defaults,
  or `--no-mailu` to skip. The mail hostname's DNS A record must point at the
  server before Caddy can issue its TLS certificate.
- **Existing Mailu** — if Mailu is already installed (`/mailu/mailu.env` or
  `/opt/mailu/mailu.env`), the installer keeps its data/compose files,
  enables its REST API, generates an API token, restarts Mailu's admin/front
  containers and writes `MAILU_API_URL`, `MAILU_API_TOKEN` and
  `MAILU_WEB_URL` into the panel `.env` automatically. You can also run this
  on demand as root: `php artisan panel:mailu-connect`.

Opt out with `--no-mysql`, `--no-phpmyadmin`, `--no-powerdns`,
`--no-fail2ban`, `--no-mailu`. On an existing installation the optional
components are **off** unless they are already installed or you pass
`--with-*`, so re-running the installer never adds services you did not ask
for. Optional component failures warn and the panel continues without that
component; check the log for details.

Fully unattended:

```bash
sudo bash install.sh --domain panel.example.com --email me@example.com --yes
```

Lean install without MySQL/phpMyAdmin/fail2ban:

```bash
sudo bash install.sh --domain panel.example.com --yes --no-mysql --no-phpmyadmin --no-fail2ban
```

### No domain? IP + port mode

Leave the domain blank (or pass no `--domain`). The installer detects the
server's public IP and serves the panel on plain HTTP:

```
http://203.0.113.10:8080/admin
```

- port `8080` by default; change with `--port`, or type `1.2.3.4:9090` at the
  domain prompt; if the port is busy it picks the next free one
- no certificate, so `SESSION_SECURE_COOKIE=false`
- UFW opens only that port
- phpMyAdmin (if enabled) gets the next port, `8081` by default
- restrict access to your own IP: `--allow-from 203.0.113.50`
- add a domain later by re-running with `--domain` — Caddy then gets a
  Let's Encrypt certificate and the panel moves to HTTPS

Useful flags: `--admin-email`, `--admin-password`, `--port`, `--allow-from`,
`--timezone Asia/Dhaka`,
`--dir`, `--php 8.4`, `--no-tls` (plain HTTP for IP/local testing),
`--reset-password`, `--skip-firewall`. See `bash install.sh --help`.

The generated admin password is printed once and saved to
`/root/panel-admin-credentials.txt` (mode 600). Everything is logged to
`/var/log/panel-install.log`.

Re-running the same command updates the code in place: an existing `.env`,
database, storage and admin password are kept; the admin is only reset with
`--reset-password`. Upgrades work with or without a `.git` checkout (server
code is synced from GitHub when needed) and preserve files under `public/`
such as verification pages.

Switching an IP install to HTTPS with a later run also updates `APP_URL`,
`SESSION_SECURE_COOKIE` and `PHPMYADMIN_URL` to the new URLs. A stock distro
Caddyfile (`:80` serving `/usr/share/caddy` or `Hello, world!`) is backed up to
`/etc/caddy/Caddyfile.stock.<timestamp>` and replaced; a custom Caddyfile is
never overwritten, and an invalid or failing Caddy config is rolled back.

> The live panel on 103.159.2.229 is deployed with `panel-deploy`; this
> installer is for fresh servers. It detects an existing `.env` and upgrades
> instead of overwriting, but it also reclaims file ownership as `root:www-data`.

## Installing the helpers by hand

This repo's package and firewall features use narrow, root-owned helpers, not a
general root shell. `panel-upgrade` handles only allowlisted package updates.

`panel-firewall` can only report UFW/listening-port status and apply validated
UFW rules; it protects the active SSH port and refuses to manage Fail2Ban entries.

The web app runs under PHP-FPM with command execution disabled. The UI only
queues firewall changes in the database; the `ports:check` CLI scheduler invokes
the restricted helper and records the result.

## Install the package-upgrade helper

What the panel can upgrade from `/admin/updates`:

- **apt packages** matching `/etc/panel-upgrade.allowlist` — by default `caddy`,
  `php8.4-*`, `php-common` and the `mysql-server*` / `mysql-client*` /
  `mysql-common` packages. Add or remove lines to change that (root-only file).
- **phpMyAdmin** — the tarball install in `/var/www/phpmyadmin` is not an apt
  package, so the agent updates it separately: it reads the latest release from
  phpmyadmin.net, downloads `phpMyAdmin-<version>-all-languages.tar.gz`, checks
  the published SHA-256, keeps `config.inc.php`, swaps the directory, reloads
  php-fpm and leaves the previous install as `/var/www/phpmyadmin.bak.<stamp>`.

The page has a per-package **Update** button and an **Update all** button. The
per-row button only queues allowlisted packages; **Update all** queues one
`system-packages` row that runs `apt-get update && apt-get upgrade` for every
package on the server, plus the phpMyAdmin tarball update when one is available.
Both only queue rows in the database. The `updates:run` scheduler command (cron,
once a minute) executes them through the agent and records the output. Service
restarts and long run times are expected for a full system upgrade.

```bash
# from the repo checkout
scp deploy/panel-upgrade root@103.159.2.229:/usr/local/bin/panel-upgrade
scp deploy/panel-upgrade.allowlist root@103.159.2.229:/etc/panel-upgrade.allowlist
ssh root@103.159.2.229 '
    chmod 755 /usr/local/bin/panel-upgrade && chown root:root /usr/local/bin/panel-upgrade
    chmod 644 /etc/panel-upgrade.allowlist && chown root:root /etc/panel-upgrade.allowlist
'
ssh root@103.159.2.229 'visudo -cf - < deploy/panel-sudoers'
ssh root@103.159.2.229 '
    install -m 440 -o root -g root deploy/panel-sudoers /etc/sudoers.d/panel-upgrade
    sudo -l -u www-data   # verify only the expected restricted helpers are allowed
'
```

Check it before clicking anything in the panel:

```bash
ssh root@103.159.2.229 '
    panel-upgrade phpmyadmin-check                 # installed + latest version
    panel-upgrade php-versions                     # installed PHP series
    panel-upgrade php-available                    # series apt can still install
    panel-upgrade php-uninstall 7.4                # purge packages for an unused series
    sudo -u www-data sudo -n /usr/local/bin/panel-upgrade phpmyadmin-check
    sudo -u www-data sudo -n /usr/local/bin/panel-upgrade upgrade nginx   # → denied
'
```

PHP series installs (`/admin/php-versions`) are normalised first, so `7.4`,
`PHP 8.6` and `8.6.1` resolve to their major.minor series. The panel lists
series available from the configured apt repositories and refuses a series those
repositories do not carry. The list is cached by `updates:check`, so run it (or
"Update all" on the updates page) after the repositories gain a PHP version.

The panel also offers an uninstall action for non-current PHP series. It refuses
to remove a series used by a Laravel/PHP domain or another queued PHP package
operation, and the helper independently refuses the system PHP series. It purges
only packages matching that exact series; it does not run `apt autoremove`.

The agent installs only the extension packages that exist in the repository
(from PHP 8.5 on, `opcache` ships inside `php-common` instead of its own
`php8.x-opcache` package) and keeps `/usr/bin/php` pointing at the version it
was before the install, so cron and composer do not silently move to the new
series. Each selected series is enabled through its matching FPM package only;
no site switches.

## Install the firewall helper

Install the root helper and its exact-command sudoers entries from a trusted
local checkout:

```bash
scp deploy/panel-firewall root@103.159.2.229:/tmp/panel-firewall
scp deploy/panel-firewall.sudoers root@103.159.2.229:/tmp/panel-firewall.sudoers
ssh root@103.159.2.229 '
    install -o root -g root -m 0755 /tmp/panel-firewall /usr/local/bin/panel-firewall
    visudo -cf /tmp/panel-firewall.sudoers
    install -o root -g root -m 0440 /tmp/panel-firewall.sudoers /etc/sudoers.d/panel-firewall
    visudo -cf /etc/sudoers.d/panel-firewall
    sudo -l -u www-data
'
```

The helper only accepts `status` and `apply` operations. It does not expose
`ufw enable`, `disable`, `reset`, default-policy changes, shell commands, or
port forwarding. Changes are audited in syslog under `panel-firewall`.

## Verify

```bash
sudo -u www-data sudo -n /usr/local/bin/panel-upgrade upgrade nope  # → denied (not allowlisted)
sudo -u www-data sudo -n /usr/local/bin/panel-upgrade refresh      # → apt-get update output
sudo -u www-data sudo -n /usr/local/bin/panel-firewall status       # → JSON UFW/socket snapshot
```

## Install the service helper

`panel-service` reloads/restarts allowlisted systemd units (`caddy`, `php*-fpm`,
`mysql`, `mariadb`, `postgresql`, `redis-server`, `redis`, `pdns`, `docker`,
`fail2ban`, `nginx`, `supervisor`), reads root's crontab for the Host schedules
page, and reads the Mailu postfix/smtp queue (`docker exec <smtp> postqueue -p`).
It never accepts arbitrary commands or units.

```bash
scp deploy/panel-service deploy/panel-service.sudoers root@103.159.2.229:/tmp/
ssh root@103.159.2.229 'install -o root -g root -m 0755 /tmp/panel-service /usr/local/bin/panel-service &&     visudo -cf /tmp/panel-service.sudoers &&     install -o root -g root -m 0440 /tmp/panel-service.sudoers /etc/sudoers.d/panel-service'
sudo -u www-data sudo -n /usr/local/bin/panel-service schedules   # → JSON root crontab
```

Audit trail: `journalctl -t panel-upgrade` and the `package_updates` table for
upgrades; `journalctl -t panel-firewall` and `firewall_rule_changes` for port
changes (Server → Ports in the panel).

## Install the Caddy config helper

Server → Caddy config (read, queue changes) and the Sites → Domains page need a
root-owned helper; the panel never writes `/etc/caddy` itself. The `caddy:apply`
scheduler command validates, backs up, installs and reloads every queued change,
and can create a missing `*.caddy` fragment (used for `panel-domains.caddy`).

```bash
scp deploy/panel-caddy deploy/panel-caddy.sudoers root@103.159.2.229:/tmp/
ssh root@103.159.2.229 '
    install -o root -g root -m 0755 /tmp/panel-caddy /usr/local/bin/panel-caddy
    visudo -cf /tmp/panel-caddy.sudoers
    install -o root -g root -m 0440 /tmp/panel-caddy.sudoers /etc/sudoers.d/panel-caddy
    visudo -cf /etc/sudoers.d/panel-caddy
'
sudo -u www-data sudo -n /usr/local/bin/panel-caddy apply /tmp/draft.caddy /etc/caddy/Caddyfile  # → JSON
```

Backups land in `/etc/caddy/backups/<UTC timestamp>/` and are pruned after 30
days. Failures restore the previous file, and validation output is shown in
Server → Caddy config.

## Maintenance page for proxied sites

`deploy/maintenance.caddy` is a drop-in `handle_errors` snippet for sites behind
`reverse_proxy` whose upstream can be unreachable. When the connection fails
(Caddy answers 502), visitors get a branded Bangla/English page with
`503 Service Unavailable` and `Retry-After: 300` instead of a blank gateway
error. Responses from a healthy upstream — including the app's own 4xx/5xx — pass
through untouched.

```bash
scp deploy/maintenance.caddy root@103.159.2.229:/etc/caddy/maintenance.caddy
ssh root@103.159.2.229 '
    chown root:root /etc/caddy/maintenance.caddy && chmod 0644 /etc/caddy/maintenance.caddy
'
```

Import it inside the site block (before `reverse_proxy`) and reload Caddy:

```
mis.fbs-du.com {
    ...
    import /etc/caddy/maintenance.caddy
    reverse_proxy https://mis.algorithmbd.com
}
```

The page is embedded in the snippet, so adding it to another proxied site only
needs the `import` line. It is currently enabled for `mis.fbs-du.com`.
