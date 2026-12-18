import tempfile
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import patch

from submitty_jobs.jobs import CreateCourse


class TestCreateCourse(unittest.TestCase):
    def run_course_creation(self, data_path, return_codes):
        log_dir = Path(data_path, "logs", "course_creation")
        log_dir.mkdir(parents=True)
        job = CreateCourse(
            {
                "semester": "s27",
                "course": "csci1100",
                "head_instructor": "instructor",
                "group_name": "csci1100_tas_www",
            }
        )
        results = [SimpleNamespace(returncode=code) for code in return_codes]
        with (
            patch("submitty_jobs.jobs.DATA_DIR", data_path),
            patch("submitty_jobs.jobs.VERIFIED_ADMIN_USER", ""),
            patch("submitty_jobs.jobs.subprocess.run", side_effect=results) as run,
        ):
            job.run_job()
        log_path = log_dir / "s27_csci1100_instructor_csci1100_tas_www.txt"
        return run, log_path.read_text()

    def test_marks_success_after_all_commands_succeed(self):
        with tempfile.TemporaryDirectory() as data_path:
            run, log = self.run_course_creation(data_path, [0, 0])

        self.assertEqual(run.call_count, 2)
        self.assertIn("COURSE_CREATION_STATUS=success", log)

    def test_stops_after_failed_command_and_marks_failure(self):
        with tempfile.TemporaryDirectory() as data_path:
            run, log = self.run_course_creation(data_path, [1, 0])

        self.assertEqual(run.call_count, 1)
        self.assertIn("command exited with status 1", log)
        self.assertIn("COURSE_CREATION_STATUS=failed", log)


if __name__ == "__main__":
    unittest.main()
