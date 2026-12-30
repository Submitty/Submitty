"""Command-line tests for the autograding log anonymizer."""

from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory
import unittest


SCRIPT = Path(__file__).resolve().parents[2] / "sbin" / "anonymize_autograding_logs.py"
LOG_ENTRY = "2026-03-14 09:26:53|0342|batch|worker1|s26/cs101/submissions/hw01/student1/2|0.02|ok\n"


class TestAnonymizeAutogradingLogs(unittest.TestCase):
    def run_script(self, *args):
        result = subprocess.run(
            [sys.executable, SCRIPT, *args], check=False, capture_output=True, text=True
        )
        self.assertEqual(result.stderr, "")
        return result

    def test_missing_arguments(self):
        result = self.run_script()
        self.assertEqual(result.returncode, 1)
        self.assertEqual(
            result.stdout, "ERROR! 3 arguments required: log_directory output_directory offset\n"
        )

    def test_matching_directories(self):
        with TemporaryDirectory() as directory:
            log = Path(directory) / "log.txt"
            log.write_text(LOG_ENTRY)
            result = self.run_script(directory, directory, "offset")
            self.assertEqual(result.returncode, 1)
            self.assertEqual(result.stdout, "ERROR! directories cannot match!\n")
            self.assertEqual(log.read_text(), LOG_ENTRY)

    def test_file_and_directory_modes_produce_matching_logs(self):
        with TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / "input"
            output = root / "output"
            source.mkdir()
            output.mkdir()
            log = source / "log.txt"
            log.write_text(LOG_ENTRY)

            single = root / "single.txt"
            file_result = self.run_script("file", log, single, "offset")
            self.assertEqual(file_result.returncode, 0)
            self.assertEqual(file_result.stdout, "")

            dir_result = self.run_script(source, output, "offset")
            self.assertEqual(dir_result.returncode, 0)
            self.assertEqual(dir_result.stdout, "processing... log.txt\n")

            anonymized = single.read_text()
            self.assertRegex(
                anonymized,
                r"^2026-03-14 09:26:53\|0342\|batch\|worker1\| s26/cs101/submissions/hw01/"
                r"[a-z]{6}/2 +\|0\.02\|ok\n$",
            )
            self.assertEqual((output / log.name).read_text(), anonymized)
            self.assertEqual(log.read_text(), LOG_ENTRY)
