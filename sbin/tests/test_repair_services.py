import os
from pathlib import Path
import subprocess
import tempfile
import unittest


SCRIPT = Path(__file__).resolve().parents[1] / "repair_services.sh"


class TestRepairServices(unittest.TestCase):
    def test_autograding_recovery_states(self):
        cases = {
            "active": False,
            "activating": False,
            "deactivating": False,
            "reloading": False,
            "failed": True,
            "inactive": True,
            "query-error": False,
        }

        for state, should_restart in cases.items():
            with self.subTest(state=state), tempfile.TemporaryDirectory() as tmp:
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
        case "$STATE" in
            active|reloading) ;;
            *) exit 3 ;;
        esac
    fi
elif [[ "$1" == tee ]]; then
    cat >/dev/null
fi

exit 0
""")
                mock.chmod(0o755)

                env = {
                    **os.environ,
                    "PATH": f"{tmp}:{os.environ['PATH']}",
                    "STATE": state,
                    "TRACE": str(trace),
                }

                subprocess.run(
                    ["bash", str(SCRIPT)],
                    env=env,
                    capture_output=True,
                    text=True,
                    check=True,
                )

                restarted = (
                    "restart_shipper_and_all_workers.py"
                    in trace.read_text()
                )

                self.assertEqual(restarted, should_restart)


if __name__ == "__main__":
    unittest.main()
