# Product

<!-- impeccable:product-schema 1 -->

## Platform

web

## Users

- Primary: VPS owners and small-team admins running their own Linux server, managing sites, databases, DNS, mail, backups, firewall and updates from one browser panel.
- Secondary: server operators with a restricted operator role (no access to destructive admin-only pages such as domains, databases, mail, backups, updates and security settings).

## Product Purpose

A self-hosted VPS control panel for everyday server operations without SSH: deploy and host sites with Caddy and PHP/Laravel, manage MySQL databases, manage authoritative DNS with PowerDNS or Cloudflare, run Mailu mail, manage PHP versions, backups, firewall and package/panel updates. Success means common server administration is fast, safe, queued through restricted helpers, and understandable from a single admin UI.

## Positioning

A free, open-source, aaPanel-style alternative tailored to this panel's Laravel stack: one-click VPS installation, restricted root helpers instead of a general root shell, first-class PowerDNS + Cloudflare DNS choices, and integrated Mailu/Server Connect workflows.

## Operating Context

- Installed on Ubuntu/Debian VPS via `deploy/install.sh`, often in IP + port mode initially and moved to a domain with HTTPS later.
- Daily workflows: add/edit domains and DNS records, create databases/users, edit files and Caddy config, manage mail domains/mailboxes/aliases, run backups and restores, review health/logs/firewall, queue updates.
- Long-running or privileged actions are queued in the database and executed by the CLI scheduler through restricted root-owned helpers (`panel-setup`, `panel-caddy`, `panel-service`, `panel-firewall`, `panel-upgrade`, `panel-update`, `panel-connect`).
- Live deployment target: `https://panel.smaitbd.com/admin/login` on `103.159.2.229`; every change is committed to `origin main`, deployed with `panel-deploy`, and verified there.

## Capabilities and Constraints

- Laravel + Filament admin panel with custom Blade pages and a custom aaPanel-inspired CSS design system (`resources/css/filament/admin/pages.css`, `shell.css`).
- Users are admins or operators; destructive and server-wide actions are admin-only and audited in the activity log.
- DNS provider is per-domain: local PowerDNS (authoritative DNS on the server) or Cloudflare API (encrypted per-domain token or `CLOUDFLARE_API_TOKEN` fallback).
- Panel web runtime runs under PHP-FPM with command execution disabled; privileged work happens only in the CLI scheduler via restricted helpers.
- `.env` and secrets stay on the server and never go to GitHub.
- Existing feature set and terminology (Sites, Domains, Mail, Setup, Databases, File manager, Web server config, Backups, Package updates, PHP versions, Connect, Firewall, Health, Logs, Scheduler) are established and should be preserved.

## Brand Commitments

- Product name: VPS Panel.
- Incumbent visual identity: aaPanel-inspired admin shell with flat white surfaces, 1px neutral borders, 4–6px radii, compact spacing, green accent (`#20a53a`, dark `#1a8a2f`), left sidebar with collapsible groups, and consistent card/table/tab patterns.
- Admin UI copy is concise English with technical terms; maintain the existing voice.

## Evidence on Hand

- Product and deployment docs: `README.md`, `PLAN.md`, `deploy/README.md`, `AGENTS.md`.
- Design system source: `resources/css/filament/admin/theme.css`, `pages.css`, `shell.css`.
- Route/page inventory: `app/Filament/Pages`, `app/Filament/Resources`, `app/Livewire`, `resources/views/filament/pages`.
- No marketing claims, testimonials, pricing pages or external brand assets exist; do not fabricate them.

## Product Principles

1. Safe by default: privileged actions are narrow, queued, audited and reversible where possible.
2. Everything important is reachable from the panel; SSH is optional, not required for routine work.
3. Dense but scannable aaPanel-style UI: consistent headers, tabs, tables and action toolbars over decorative layouts.
4. One source of truth for server state; show clear status, errors and next steps instead of hiding failures.
5. Preserve existing workflows and terminology while improving clarity and responsiveness.
