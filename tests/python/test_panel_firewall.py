import importlib.util
import unittest
from pathlib import Path
from importlib.machinery import SourceFileLoader
from unittest import mock


HELPER_PATH = Path(__file__).resolve().parents[2] / "deploy" / "panel-firewall"
LOADER = SourceFileLoader("panel_firewall", str(HELPER_PATH))
SPEC = importlib.util.spec_from_loader("panel_firewall", LOADER)
panel_firewall = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(panel_firewall)


class PanelFirewallHelperTest(unittest.TestCase):
    def test_parser_groups_ipv4_and_ipv6_rules_and_protects_ssh(self):
        output = "\n".join(
            [
                "[ 1] 2222/tcp LIMIT IN Anywhere",
                "[ 2] 80/tcp ALLOW IN Anywhere",
                "[ 3] 80/tcp ALLOW IN Anywhere (v6)",
                "[ 4] Anywhere REJECT IN 192.0.2.10 # by Fail2Ban after 3 attempts",
                "[ 5] OpenSSH ALLOW IN Anywhere",
            ]
        )

        rules, fail2ban_count, unmanaged_count = panel_firewall.parse_ufw_rules(output, {2222})

        self.assertEqual(2, len(rules))
        self.assertEqual(2, next(rule for rule in rules if rule["port"] == 80)["count"])
        self.assertTrue(next(rule for rule in rules if rule["port"] == 2222)["protected"])
        self.assertEqual(1, fail2ban_count)
        self.assertEqual(1, unmanaged_count)

    def test_listener_parser_returns_process_names_without_pids(self):
        output = 'tcp LISTEN 0 1024 0.0.0.0:8080 0.0.0.0:* users:(("caddy",pid=42,fd=3))'

        listeners = panel_firewall.parse_listener_lines(output)

        self.assertEqual(
            [{"protocol": "tcp", "port": 8080, "address": "0.0.0.0", "process": "caddy"}],
            listeners,
        )

    def test_payload_accepts_only_expected_allow_and_delete_shapes(self):
        allow = {
            "operation": "allow",
            "port": 443,
            "protocol": "tcp",
            "source": "192.0.2.15",
        }
        delete = {"operation": "delete", "rule_key": "a" * 64}

        self.assertEqual(allow, panel_firewall.validate_payload(allow.copy()))
        self.assertEqual(delete, panel_firewall.validate_payload(delete.copy()))

    def test_payload_rejects_bad_ports_source_and_unexpected_fields(self):
        invalid_payloads = [
            {"operation": "allow", "port": 65536, "protocol": "tcp", "source": None},
            {"operation": "allow", "port": 80, "protocol": "tcp", "source": "127.0.0.1;id"},
            {"operation": "allow", "port": 80, "protocol": "tcp", "source": None, "command": "id"},
        ]

        for payload in invalid_payloads:
            with self.subTest(payload=payload):
                with self.assertRaises(ValueError):
                    panel_firewall.validate_payload(payload)

    def test_apply_refuses_to_change_the_active_ssh_port(self):
        payload = {"operation": "deny", "port": 2222, "protocol": "tcp", "source": None}
        status = {"active": True, "ssh_ports": [2222]}

        with mock.patch.object(panel_firewall, "read_status", return_value=status):
            with mock.patch.object(panel_firewall, "run_command") as run_command:
                with self.assertRaisesRegex(RuntimeError, "SSH port is protected"):
                    panel_firewall.apply_rule(payload)

        run_command.assert_not_called()

    def test_apply_refuses_to_change_rules_while_ufw_is_inactive(self):
        payload = {"operation": "allow", "port": 8080, "protocol": "tcp", "source": None}
        status = {"active": False, "ssh_ports": [2222]}

        with mock.patch.object(panel_firewall, "read_status", return_value=status):
            with mock.patch.object(panel_firewall, "run_command") as run_command:
                with self.assertRaisesRegex(RuntimeError, "UFW is inactive"):
                    panel_firewall.apply_rule(payload)

        run_command.assert_not_called()


if __name__ == "__main__":
    unittest.main()
