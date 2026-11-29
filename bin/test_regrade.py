"""
Unit tests for bin/regrade.py.

Run from the repository root with:
    python3 -m unittest discover -s bin/tests -t bin -v
"""

import datetime
import importlib.util
import json
import os
from pathlib import Path
import sys
import tempfile
import types
import unittest
from unittest import mock

BIN_DIR = Path(__file__).resolve().parents[1]
REPO_DIR = BIN_DIR.parent

# regrade.py imports submitty_utils; fall back to the copy in this repository
# when the package has not been pip-installed.
try:
    import submitty_utils  # noqa: F401
except ImportError:
    sys.path.insert(0, str(REPO_DIR / "python_submitty_utils"))

# Lightweight stand-ins, used only when the real packages are not installed.
try:
    import tzlocal  # noqa: F401
except ImportError:
    _tzlocal = types.ModuleType("tzlocal")
    _tzlocal.get_localzone = lambda: datetime.timezone.utc
    sys.modules["tzlocal"] = _tzlocal
try:
    import pause  # noqa: F401
except ImportError:
    _pause = types.ModuleType("pause")
    _pause.until = lambda _when: None
    sys.modules["pause"] = _pause


def load_regrade_module():
    """Import bin/regrade.py without needing a real config/submitty.json."""
    fake_config = json.dumps({"submitty_data_dir": "/unused"})
    spec = importlib.util.spec_from_file_location("regrade", BIN_DIR / "regrade.py")
    module = importlib.util.module_from_spec(spec)
    with mock.patch("builtins.open", mock.mock_open(read_data=fake_config)):
        spec.loader.exec_module(module)
    return module


regrade = load_regrade_module()


def write_json(path, data):
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps(data))


class RegradeTestCase(unittest.TestCase):
    """Builds a small fake Submitty data directory for each test."""

    def setUp(self):
        self._tmp = tempfile.TemporaryDirectory()
        self.data_root = Path(self._tmp.name)
        self.courses = self.data_root / "courses"
        self.queue_dir = self.data_root / "to_be_graded_queue"
        self.queue_dir.mkdir()

        course = self.courses / "f24" / "csci1200"
        write_json(course / "config" / "build" / "build_hw1.json",
                   {"required_capabilities": "cpp", "max_possible_grading_time": 90})
        submissions = course / "submissions" / "hw1"

        # alice: individual user, two versions, version 2 active, v1 was a VCS checkout
        (submissions / "alice" / "1").mkdir(parents=True)
        (submissions / "alice" / "2").mkdir(parents=True)
        write_json(submissions / "alice" / "user_assignment_settings.json", {"active_version": 2})
        write_json(course / "results" / "hw1" / "alice" / "1" / "history.json",
                   [{"revision": "abc123"}])

        # team1: team submission, one version
        (submissions / "team1" / "1").mkdir(parents=True)
        write_json(submissions / "team1" / "user_assignment_settings.json",
                   {"active_version": 1, "team_history": []})

        patches = [
            mock.patch.object(regrade, "SUBMITTY_DATA_DIR", str(self.data_root)),
            mock.patch.object(regrade.os, "system"),
            mock.patch.dict(os.environ, {"SUDO_USER": "instructor"}),
        ]
        for patch in patches:
            patch.start()
            self.addCleanup(patch.stop)
        self.addCleanup(self._tmp.cleanup)

    def run_main(self, *argv):
        with mock.patch.object(sys, "argv", ["regrade.py", *argv]), \
                mock.patch("builtins.print"):
            regrade.main()

    def queued_items(self):
        return {f.name: json.loads(f.read_text()) for f in self.queue_dir.iterdir()}


class TestMain(RegradeTestCase):

    def test_queues_every_version_under_gradeable(self):
        self.run_main("--no_input", str(self.courses / "f24" / "csci1200" / "submissions" / "hw1"))
        self.assertEqual(sorted(self.queued_items()), [
            "f24__csci1200__hw1__alice__1",
            "f24__csci1200__hw1__alice__2",
            "f24__csci1200__hw1__team1__1",
        ])

    def test_individual_queue_item_contents(self):
        self.run_main(str(self.courses / "f24" / "csci1200" / "submissions" / "hw1" / "alice" / "1"))
        item = self.queued_items()["f24__csci1200__hw1__alice__1"]
        item.pop("queue_time")
        self.assertEqual(item, {
            "term": "f24", "course": "csci1200", "gradeable": "hw1",
            "user": "alice", "team": "", "who": "alice", "is_team": False,
            "version": "1", "vcs_checkout": True, "revision": "abc123",
            "required_capabilities": "cpp", "regrade": True,
            "max_possible_grading_time": 90, "regrade_by": "instructor",
        })

    def test_team_queue_item_has_no_revision(self):
        self.run_main(str(self.courses / "f24" / "csci1200" / "submissions" / "hw1" / "team1"))
        item = self.queued_items()["f24__csci1200__hw1__team1__1"]
        self.assertTrue(item["is_team"])
        self.assertEqual((item["user"], item["team"]), ("", "team1"))
        self.assertFalse(item["vcs_checkout"])
        self.assertNotIn("revision", item)

    def test_active_only_skips_inactive_versions(self):
        self.run_main("--active_only", str(self.courses / "f24" / "csci1200" / "submissions" / "hw1" / "alice"))
        self.assertEqual(list(self.queued_items()), ["f24__csci1200__hw1__alice__2"])

    def test_relative_path_and_trailing_slash(self):
        with mock.patch.object(regrade.os, "getcwd", return_value=str(self.courses / "f24")):
            self.run_main("csci1200/submissions/hw1/team1/")
        self.assertEqual(list(self.queued_items()), ["f24__csci1200__hw1__team1__1"])

    def test_wildcard_pattern(self):
        self.run_main(str(self.courses / "f24" / "csci1200" / "submissions" / "hw1" / "*" / "1"))
        self.assertEqual(sorted(self.queued_items()), [
            "f24__csci1200__hw1__alice__1", "f24__csci1200__hw1__team1__1"])

    def test_path_outside_data_dir_is_rejected(self):
        with self.assertRaises(SystemExit):
            self.run_main("/tmp/not_submitty")
        self.assertEqual(self.queued_items(), {})

    def test_path_must_go_through_submissions(self):
        with self.assertRaises(SystemExit):
            self.run_main(str(self.courses / "f24" / "csci1200" / "results"))

    def test_no_path_given(self):
        with self.assertRaises(SystemExit):
            self.run_main()

    def test_large_queue_asks_for_confirmation(self):
        alice = self.courses / "f24" / "csci1200" / "submissions" / "hw1" / "alice"
        for version in range(3, 53):
            (alice / str(version)).mkdir()
        with mock.patch("builtins.input", return_value="n") as fake_input:
            with self.assertRaises(SystemExit):
                self.run_main(str(alice))
        fake_input.assert_called_once()
        self.assertEqual(self.queued_items(), {})


class TestReplayValidation(RegradeTestCase):

    def test_range_must_be_on_one_day(self):
        with self.assertRaises(SystemExit), mock.patch("builtins.print"):
            regrade.replay(datetime.datetime(2024, 2, 14, 10), datetime.datetime(2024, 2, 15, 9))

    def test_start_must_be_before_end(self):
        with self.assertRaises(SystemExit), mock.patch("builtins.print"):
            regrade.replay(datetime.datetime(2024, 2, 14, 10), datetime.datetime(2024, 2, 14, 10))


class TestReplay(RegradeTestCase):

    START = "2024-02-14 10:00:00 -0500"
    END = "2024-02-14 11:00:00 -0500"

    def setUp(self):
        super().setUp()
        log_dir = self.data_root / "logs"
        log_dir.mkdir()
        log_lines = [
            "2024-02-14 09:59:00 -0500 | 1 | INTERACTIVE | x | f24/csci1200/submissions/hw1/early/1 | wait: 1.0 |",
            "2024-02-14 10:05:00 -0500 | 2 | INTERACTIVE | x | f24/csci1200/submissions/hw1/alice/1 | wait: 1.0 |",
            "2024-02-14 10:06:00 -0500 | 3 | INTERACTIVE | x | f24/csci1200/submissions/hw1/alice/1 | grade: 4.0 |",
            "2024-02-14 10:07:00 -0500 | 4 | BATCH       | x | f24/csci1200/submissions/hw1/batch/1 | wait: 1.0 |",
            "2024-02-14 10:08:00 -0500 | 5 | INTERACTIVE | x |  | wait: 1.0 |",
            "2024-02-14 10:09:00 -0500 | 6 | INTERACTIVE | x | f24/csci2600/submissions/hw1/other/1 | wait: 1.0 |",
            "2024-02-14 10:10:00 -0500 | 7 | INTERACTIVE | x | f24/csci1100/submissions/lab1/bob/3 | wait: 2.0 |",
            "2024-02-14 11:30:00 -0500 | 8 | INTERACTIVE | x | f24/csci1200/submissions/hw1/late/1 | wait: 1.0 |",
        ]
        (log_dir / "20240214.txt").write_text("\n".join(log_lines) + "\n")
        patch = mock.patch.object(regrade, "AUTOGRADING_LOG_DIR", str(log_dir))
        patch.start()
        self.addCleanup(patch.stop)

    def test_replay_queues_only_matching_grading_starts(self):
        with mock.patch("builtins.print"), mock.patch.object(regrade.pause, "until") as fake_until:
            regrade.replay(regrade.dateutils.read_submitty_date(self.START),
                           regrade.dateutils.read_submitty_date(self.END))
        self.assertEqual(sorted(self.queued_items()), [
            "f24__csci1100__lab1__bob__3", "f24__csci1200__hw1__alice__1"])
        self.assertEqual(fake_until.call_count, 2)
        item = self.queued_items()["f24__csci1100__lab1__bob__3"]
        item.pop("queue_time")
        self.assertEqual(item, {
            "term": "f24", "course": "csci1100", "gradeable": "lab1", "user": "bob",
            "team": "", "who": "bob", "is_team": False, "version": "3",
            "required_capabilities": "default", "regrade": True,
            "max_possible_grading_time": -1, "regrade_by": "instructor",
        })

    def test_replay_main_entry_point(self):
        with mock.patch.object(regrade.pause, "until"):
            with self.assertRaises(SystemExit):
                self.run_main("--replay", self.START, self.END)
        self.assertEqual(len(self.queued_items()), 2)


class TestHelpers(unittest.TestCase):

    def test_is_grading_start_entry(self):
        self.assertTrue(regrade.is_grading_start_entry(["t", "1", "INTERACTIVE", "", "job", " wait: 1.0"]))
        self.assertFalse(regrade.is_grading_start_entry(["t", "1", " BATCH ", "", "job", " wait: 1.0"]))
        self.assertFalse(regrade.is_grading_start_entry(["t", "1", "INTERACTIVE", "", "job", " grade: 1.0"]))

    def test_get_autograding_log_path(self):
        path = regrade.get_autograding_log_path(datetime.date(2024, 3, 5))
        self.assertEqual(path, os.path.join(regrade.AUTOGRADING_LOG_DIR, "20240305.txt"))

    def test_build_submission_pattern_fills_missing_parts_with_wildcards(self):
        base = ["", "data", "courses"]
        self.assertEqual(regrade.build_submission_pattern(base, 3), "*/*/submissions/*/*/*")
        self.assertEqual(regrade.build_submission_pattern(base + ["f24", "cs1"], 3),
                         "f24/cs1/submissions/*/*/*")
        self.assertEqual(
            regrade.build_submission_pattern(base + ["f24", "cs1", "submissions", "hw1", "bob", "2"], 3),
            "f24/cs1/submissions/hw1/bob/2")
        with self.assertRaises(SystemExit):
            regrade.build_submission_pattern(base + ["f24", "cs1", "results"], 3)

    def test_to_absolute_path(self):
        with mock.patch.object(regrade.os, "getcwd", return_value="/home/me"):
            self.assertEqual(regrade.to_absolute_path("."), "/home/me")
            self.assertEqual(regrade.to_absolute_path("hw1/"), "/home/me/hw1")
            self.assertEqual(regrade.to_absolute_path("/abs/path/"), "/abs/path")

    def test_confirm_large_queue(self):
        with mock.patch("builtins.input") as fake_input:
            regrade.confirm_large_queue(regrade.LARGE_QUEUE_THRESHOLD, no_input=False)
            regrade.confirm_large_queue(regrade.LARGE_QUEUE_THRESHOLD + 1, no_input=True)
            fake_input.assert_not_called()
        with mock.patch("builtins.input", return_value="Y"):
            regrade.confirm_large_queue(regrade.LARGE_QUEUE_THRESHOLD + 1, no_input=False)

    def test_is_same_day(self):
        self.assertTrue(regrade.is_same_day(datetime.datetime(2024, 1, 1, 1), datetime.datetime(2024, 1, 1, 23)))
        self.assertFalse(regrade.is_same_day(datetime.datetime(2024, 1, 1), datetime.datetime(2024, 1, 2)))


if __name__ == "__main__":
    unittest.main()
