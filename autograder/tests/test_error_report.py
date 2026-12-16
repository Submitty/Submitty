import json
import os
import stat
import tempfile
import unittest
from unittest.mock import MagicMock, patch

from autograder import error_report


def make_config(data_dir: str) -> MagicMock:
    config = MagicMock()
    config.submitty = {"submitty_data_dir": data_dir}
    return config


def make_queue_obj(**overrides):
    queue_obj = {
        "term": "f26",
        "course": "course",
        "gradeable": "hw1",
        "who": "student",
        "version": 1,
    }
    queue_obj.update(overrides)
    return queue_obj


class ComputeResultsPathTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.config = make_config(self.tmp.name)

    def test_valid_path_with_term_key(self):
        path = error_report.compute_results_path(self.config, make_queue_obj())
        expected = os.path.join(
            self.tmp.name, "courses", "f26", "course", "results", "hw1", "student", "1"
        )
        self.assertEqual(path, expected)

    def test_semester_key_fallback(self):
        queue_obj = make_queue_obj()
        queue_obj["semester"] = queue_obj.pop("term")
        path = error_report.compute_results_path(self.config, queue_obj)
        self.assertTrue(
            path.endswith(os.path.join("f26", "course", "results", "hw1", "student", "1"))
        )

    def test_term_key_preferred_over_semester(self):
        queue_obj = make_queue_obj(semester="s99")
        path = error_report.compute_results_path(self.config, queue_obj)
        self.assertIn(os.path.join("courses", "f26"), path)

    def test_missing_required_keys_return_none(self):
        for key in ("term", "course", "gradeable", "who", "version"):
            with self.subTest(key=key):
                queue_obj = make_queue_obj()
                del queue_obj[key]
                self.assertIsNone(error_report.compute_results_path(self.config, queue_obj))

    def test_generate_output_returns_none(self):
        self.assertIsNone(
            error_report.compute_results_path(self.config, make_queue_obj(generate_output=True))
        )

    def test_path_traversal_component_rejected(self):
        for key in ("term", "course", "gradeable", "who"):
            with self.subTest(key=key):
                queue_obj = make_queue_obj(**{key: "../../outside"})
                self.assertIsNone(error_report.compute_results_path(self.config, queue_obj))

    def test_unsafe_or_blank_components_rejected(self):
        for bad in (True, False, "", "   ", ".", "..", "a\\b", "a\x00b"):
            with self.subTest(value=bad):
                self.assertIsNone(
                    error_report.compute_results_path(self.config, make_queue_obj(who=bad))
                )

    def test_non_dict_returns_none(self):
        self.assertIsNone(error_report.compute_results_path(self.config, None))
        self.assertIsNone(error_report.compute_results_path(self.config, "queue.json"))


class WriteAutogradingErrorTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.config = make_config(self.tmp.name)

    def payload_path(self, queue_obj=None):
        path = error_report.compute_results_path(self.config, queue_obj or make_queue_obj())
        return os.path.join(path, error_report.ERROR_FILE_NAME)

    def read_payload(self, queue_obj=None):
        with open(self.payload_path(queue_obj)) as infile:
            return json.load(infile)

    def write(self, **kwargs):
        params = {
            "source": "worker",
            "error_type": "worker_crash",
            "message": error_report.MSG_WORKER_CRASH,
            "detail": "ValueError: boom",
            "job_id": "abc123",
        }
        params.update(kwargs)
        return error_report.write_autograding_error(
            self.config, params.pop("queue_obj", make_queue_obj()), **params
        )

    def test_writes_valid_schema(self):
        self.assertTrue(self.write())
        payload = self.read_payload()
        self.assertEqual(
            set(payload),
            {
                "schema_version",
                "source",
                "error_type",
                "message",
                "detail",
                "timestamp",
                "job_id",
            },
        )
        self.assertEqual(payload["schema_version"], error_report.SCHEMA_VERSION)
        self.assertEqual(payload["source"], "worker")
        self.assertEqual(payload["error_type"], "worker_crash")
        self.assertEqual(payload["message"], error_report.MSG_WORKER_CRASH)
        self.assertEqual(payload["detail"], "ValueError: boom")
        self.assertEqual(payload["job_id"], "abc123")
        self.assertTrue(payload["timestamp"])
        # A successful write must not spam the daemon log.
        self.config.logger.log_message.assert_not_called()

    def test_creates_missing_results_directory(self):
        results_dir = error_report.compute_results_path(self.config, make_queue_obj())
        self.assertFalse(os.path.exists(results_dir))
        self.assertTrue(self.write())
        self.assertTrue(os.path.isfile(self.payload_path()))

    def test_idempotent_overwrite_leaves_no_tmp_file(self):
        self.assertTrue(self.write(message="first failure"))
        self.assertTrue(self.write(message="second failure"))
        payload = self.read_payload()
        self.assertEqual(payload["message"], "second failure")
        results_dir = error_report.compute_results_path(self.config, make_queue_obj())
        self.assertEqual(os.listdir(results_dir), [error_report.ERROR_FILE_NAME])

    def test_file_is_group_readable(self):
        self.assertTrue(self.write())
        mode = stat.S_IMODE(os.stat(self.payload_path()).st_mode)
        self.assertEqual(mode, 0o644)

    def test_blank_message_rejected_and_logged(self):
        for bad in ("", "   ", None, 42):
            with self.subTest(message=bad):
                self.config.logger.log_message.reset_mock()
                self.assertFalse(self.write(message=bad))
                self.config.logger.log_message.assert_called()
                self.assertFalse(os.path.exists(self.payload_path()))

    def test_malformed_queue_obj_rejected_before_touching_disk(self):
        queue_obj = make_queue_obj()
        del queue_obj["who"]
        self.assertFalse(self.write(queue_obj=queue_obj))
        self.config.logger.log_message.assert_called()
        self.assertFalse(os.path.exists(os.path.join(self.tmp.name, "courses")))

    def test_non_dict_queue_obj_rejected(self):
        self.assertFalse(self.write(queue_obj=None))
        self.config.logger.log_message.assert_called()

    def test_generate_output_skipped_without_logging(self):
        self.assertFalse(self.write(queue_obj=make_queue_obj(generate_output=True)))
        # Intentional no-op, not an error: keep daemon logs clean.
        self.config.logger.log_message.assert_not_called()
        self.assertFalse(os.path.exists(os.path.join(self.tmp.name, "courses")))

    def test_unwritable_directory_logged_not_raised(self):
        results_dir = error_report.compute_results_path(self.config, make_queue_obj())
        os.makedirs(os.path.dirname(results_dir), exist_ok=True)
        # Blocking the directory path with a regular file fails deterministically
        # across root, non-root, and Windows/DrvFS mounts.
        with open(results_dir, "w", encoding="utf-8") as blocker:
            blocker.write("not a directory")

        self.assertFalse(self.write())
        self.config.logger.log_message.assert_called()
        self.assertFalse(os.path.exists(self.payload_path()))

    def test_permission_error_cleans_up_tmp_file(self):
        results_dir = error_report.compute_results_path(self.config, make_queue_obj())
        os.makedirs(results_dir, exist_ok=True)
        with patch("builtins.open", side_effect=PermissionError("permission denied")):
            self.assertFalse(self.write())
        self.config.logger.log_message.assert_called()
        self.assertEqual(os.listdir(results_dir), [])

    def test_utf8_detail_preserved(self):
        self.assertTrue(self.write(detail="ValueError: café — naïve"))
        payload = self.read_payload()
        self.assertEqual(payload["detail"], "ValueError: café — naïve")

    def test_multiline_message_collapsed_to_single_line(self):
        self.assertTrue(self.write(message="line one\nline two\r\nline three"))
        payload = self.read_payload()
        self.assertEqual(payload["message"], "line one line two line three")
        self.assertNotIn("\n", payload["message"])

    def test_long_fields_truncated(self):
        self.assertTrue(self.write(message="m" * 400, detail="d" * 600, error_type="e" * 400))
        payload = self.read_payload()
        self.assertEqual(len(payload["message"]), error_report.MAX_MESSAGE_CHARS)
        self.assertTrue(payload["message"].endswith("..."))
        self.assertEqual(len(payload["detail"]), error_report.MAX_DETAIL_CHARS)
        self.assertTrue(payload["detail"].endswith("..."))
        self.assertLessEqual(len(payload["error_type"]), error_report.MAX_MESSAGE_CHARS)

    def test_job_id_omitted_when_not_provided(self):
        self.assertTrue(self.write(job_id=None))
        payload = self.read_payload()
        self.assertNotIn("job_id", payload)

    def test_no_compatible_worker_message_mentions_capability(self):
        message = error_report.msg_no_compatible_worker("notebook")
        self.assertIn("notebook", message)
        self.assertIn("contact your instructor", message)
        self.assertLessEqual(len(message), error_report.MAX_MESSAGE_CHARS)


class SummarizeTracebackTest(unittest.TestCase):
    def test_last_line_of_traceback(self):
        text = (
            "Traceback (most recent call last):\n"
            '  File "worker.py", line 106, in run\n'
            "    raise ValueError(msg)\n"
            "ValueError: simulated crash"
        )
        self.assertEqual(error_report.summarize_traceback(text), "ValueError: simulated crash")

    def test_ignores_blank_lines(self):
        self.assertEqual(error_report.summarize_traceback("\n  \nboom \n \n"), "boom")

    def test_empty_and_none_input(self):
        self.assertEqual(error_report.summarize_traceback(""), "")
        self.assertEqual(error_report.summarize_traceback(None), "")
        self.assertEqual(error_report.summarize_traceback(" \n\t\n "), "")

    def test_single_line_passthrough(self):
        self.assertEqual(error_report.summarize_traceback("plain error"), "plain error")

    def test_crlf_endings(self):
        self.assertEqual(
            error_report.summarize_traceback("frame a\r\n\tValueError: x\r\n"), "ValueError: x"
        )


if __name__ == "__main__":
    unittest.main()
