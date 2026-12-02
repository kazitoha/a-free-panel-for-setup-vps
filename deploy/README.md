# Panel agent installation (VPS: 103.159.2.229)

`panel-upgrade` is the only path from the panel to root. It is a single
root-owned script with a package allowlist; www-data can call it via sudo and
nothing else. The web app runs under PHP-FPM with `shell_exec` disabled, so
upgrades are requested in the DB (`package_updates.status = requested`) and the
scheduler (`updates:run`, CLI) executes them within a minute.

## Install on the VPS

```bash
# from the repo checkout
scp deploy/panel-upgrade root@103.159.2.229:/usr/local/bin/panel-upgrade
ssh root@103.159.2.229 '
    chmod 755 /usr/local/bin/panel-upgrade && chown root:root /usr/local/bin/panel-upgrade
    # edit the allowlist to taste, then:
    scp <allowlist> root@103.159.2.229:/etc/panel-upgrade.allowlist
    chmod 644 /etc/panel-upgrade.allowlist && chown root:root /etc/panel-upgrade.allowlist
'
ssh root@103.159.2.229 'visudo -cf - < deploy/panel-sudoers'
ssh root@103.159.2.229 '
    install -m 440 -o root -g root deploy/panel-sudoers /etc/sudoers.d/panel-upgrade
    sudo -l -u www-data   # verify www-data only gets panel-upgrade
'
```

## Verify

```bash
sudo -u www-data sudo -n /usr/local/bin/panel-upgrade upgrade nope  # → denied (not allowlisted)
sudo -u www-data sudo -n /usr/local/bin/panel-upgrade refresh      # → apt-get update output
```

Audit trail: `journalctl -t panel-upgrade` plus the `package_updates` table in
the panel (Upgrade history on `/admin/updates`).
