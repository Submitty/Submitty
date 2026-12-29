"""Exercise the exit status of the autograding log summary command."""

import subprocess
import sys
import tempfile
import unittest
from pathlib import Path


SCRIPT = Path(__file__).resolve().parents[2] / "sbin" / "count_autograding_logs.py"
USAGE_ERROR = "ERROR! 1 arguments required: log_directory\n"


class TestCountAutogradingLogs(unittest.TestCase):
    def test_wrong_argument_count(self):
        for args in ([], ["first", "second"]):
            with self.subTest(args=args):
                result = subprocess.run(
                    [sys.executable, str(SCRIPT), *args],
                    capture_output=True,
                    text=True,
                    check=False,
                )
                self.assertEqual(result.returncode, 1)
                self.assertEqual(result.stdout, USAGE_ERROR)
                self.assertEqual(result.stderr, "")

    def test_empty_log_directory_succeeds(self):
        with tempfile.TemporaryDirectory() as directory:
            result = subprocess.run(
                [sys.executable, str(SCRIPT), directory],
                capture_output=True,
                text=True,
                check=False,
            )
        self.assertEqual(result.returncode, 0)
        self.assertEqual(result.stdout, "")
        self.assertEqual(result.stderr, "")


if __name__ == "__main__":
    unittest.main()
