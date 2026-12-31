import os
from pathlib import Path
import subprocess
import tempfile
import unittest


SCRIPT = Path(__file__).resolve().parents[1] / "repair_services.sh"
SYSTEMCTL_SERVICES = (
    "nginx",
    "apache2",
    "postgresql",
    "submitty_websocket_server",
    "submitty_daemon_jobs_handler",
)


class TestRepairServices(unittest.TestCase):
    def run_repair(
        self,
        state,
        failed_service="",
        fail_restart=False,
        fail_logging=False,
        shipper_restored=True,
    ):
        with tempfile.TemporaryDirectory() as tmp:
            directory = Path(tmp)
            trace = directory / "trace"
            mock = directory / "sudo"

            mock.write_text("""#!/usr/bin/env bash
echo "$*" >> "$TRACE"

if [[ "$1" == systemctl && "$2" == show ]]; then
    [[ "$STATE" == query-error ]] && exit 1
    echo "$STATE"
elif [[ "$1" == systemctl && "$2" == is-active ]]; then
    if [[ "$4" == submitty_autograding_shipper ]]; then
        [[ "$SHIPPER_RESTORED" == 1 ]] || exit 3
    elif [[ "$4" == "$FAILED_SERVICE" ]]; then
        exit 3
    fi
elif [[ "$1" == systemctl && "$2" == status ]]; then
    exit 3
elif [[ "$1" == systemctl && "$2" == restart ]]; then
    [[ "$FAIL_RESTART" == 1 ]] && exit 1
elif [[ "$1" == /usr/local/submitty/venv/bin/python3 ]]; then
    [[ "$FAIL_RESTART" == 1 ]] && exit 1
elif [[ "$1" == tee ]]; then
    cat >/dev/null
    [[ "$FAIL_LOGGING" == 1 ]] && exit 1
fi

exit 0
""")
            mock.chmod(0o755)

            env = {
                **os.environ,
                "PATH": f"{tmp}:{os.environ['PATH']}",
                "STATE": state,
                "SHIPPER_RESTORED": str(int(shipper_restored)),
                "TRACE": str(trace),
                "FAILED_SERVICE": failed_service,
                "FAIL_RESTART": str(int(fail_restart)),
                "FAIL_LOGGING": str(int(fail_logging)),
            }

            result = subprocess.run(
                ["bash", str(SCRIPT)],
                env=env,
                capture_output=True,
                text=True,
                check=False,
            )
            commands = trace.read_text().splitlines()

        for service in SYSTEMCTL_SERVICES:
            self.assertIn(f"systemctl is-active --quiet {service}", commands)
        self.assertIn(
            "systemctl show submitty_autograding_shipper --property=ActiveState --value",
            commands,
        )
        return result.returncode, commands

    def test_helper_succeeds_but_shipper_stays_down(self):
        code, commands = self.run_repair("inactive", shipper_restored=False)
        self.assertEqual(code, 1)
        restart = next(
            i for i, cmd in enumerate(commands) if "restart_shipper_and_all_workers.py" in cmd
        )
        check = "systemctl is-active --quiet submitty_autograding_shipper"
        self.assertIn(check, commands[restart + 1 :])

    def test_autograding_recovery_states(self):
        cases = {
            "active": (False, 0),
            "activating": (False, 0),
            "deactivating": (False, 0),
            "reloading": (False, 0),
            "failed": (True, 0),
            "inactive": (True, 0),
            "query-error": (False, 1),
        }

        for state, (should_restart, expected_code) in cases.items():
            with self.subTest(state=state):
                code, commands = self.run_repair(state)
                restarted = any("restart_shipper_and_all_workers.py" in cmd for cmd in commands)

                self.assertEqual(restarted, should_restart)
                self.assertEqual(code, expected_code)

    def test_autograding_repair_errors(self):
        for failure in ("restart", "logging"):
            with self.subTest(failure=failure):
                code, commands = self.run_repair(
                    "failed", fail_restart=failure == "restart", fail_logging=failure == "logging"
                )
                self.assertEqual(code, 1)
                self.assertTrue(
                    any("restart_shipper_and_all_workers.py" in cmd for cmd in commands)
                )

    def test_systemctl_repair_errors(self):
        for service in SYSTEMCTL_SERVICES:
            for failure in ("restart", "logging"):
                with self.subTest(service=service, failure=failure):
                    code, commands = self.run_repair(
                        "active",
                        failed_service=service,
                        fail_restart=failure == "restart",
                        fail_logging=failure == "logging",
                    )
                    self.assertEqual(code, 1)
                    self.assertIn(f"systemctl restart {service}", commands)

    def test_systemctl_repair_success(self):
        code, commands = self.run_repair("active", failed_service="nginx")
        self.assertEqual(code, 0)
        self.assertIn("systemctl restart nginx", commands)


if __name__ == "__main__":
    unittest.main()
