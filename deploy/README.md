# Panel agent installation (VPS: 103.159.2.229)

This repo's package and firewall features use narrow, root-owned helpers, not a
general root shell. `panel-upgrade` handles only allowlisted package updates.
`panel-firewall` can only report UFW/listening-port status and apply validated
UFW rules; it protects the active SSH port and refuses to manage Fail2Ban entries.

The web app runs under PHP-FPM with command execution disabled. The UI only
queues firewall changes in the database; the `ports:check` CLI scheduler invokes
the restricted helper and records the result.

## Install the package-upgrade helper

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
    sudo -l -u www-data   # verify only the expected restricted helpers are allowed
'
```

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

Audit trail: `journalctl -t panel-upgrade` and the `package_updates` table for
upgrades; `journalctl -t panel-firewall` and `firewall_rule_changes` for port
changes (Server → Ports in the panel).
