import fcntl
import json
import shutil
import tempfile
import threading
import unittest
from pathlib import Path
from unittest.mock import patch

from submitty_jobs import handler


class _DummyJob:
    ran: list[dict] = []

    def __init__(self, job_details: dict):
        self.job_details = job_details

    def has_required_keys(self) -> bool:
        return True

    def validate_job_details(self) -> bool:
        return True

    def run_job(self) -> None:
        self.ran.append(self.job_details)


class TestHandlerProcessJob(unittest.TestCase):
    def setUp(self):
        self.tmp_dir = tempfile.TemporaryDirectory()
        self.queue_dir = Path(self.tmp_dir.name)
        self.logs: list[str] = []
        _DummyJob.ran = []

    def tearDown(self):
        self.tmp_dir.cleanup()

    def test_retries_partial_json_until_complete(self):
        job_name = "partial.json"
        job_path = self.queue_dir / job_name
        job_path.write_text('{"job": "Dum')
        sleep_calls: list[float] = []

        def finish_write_on_sleep(seconds: float):
            sleep_calls.append(seconds)
            with open(job_path, "w") as job_file:
                json.dump({"job": "DummyJob", "id": 1}, job_file)
                job_file.flush()

        with (
            patch.object(handler, "QUEUE_DIR", self.queue_dir),
            patch.object(handler, "logMessage", side_effect=self.logs.append),
            patch.object(handler.time, "sleep", side_effect=finish_write_on_sleep),
            patch.object(handler.jobs, "DummyJob", _DummyJob, create=True),
        ):
            handler.process_job(job_name)

        self.assertEqual(sleep_calls, [0.05])
        self.assertEqual(_DummyJob.ran, [{"job": "DummyJob", "id": 1}])
        processing_path = self.queue_dir / f"PROCESSING_{job_name}"
        self.assertTrue(processing_path.exists())
        self.assertEqual(job_path.stat().st_mtime, processing_path.stat().st_mtime)
        self.assertTrue(any("retrying" in msg for msg in self.logs))

    def test_waits_for_exclusive_lock_without_retrying(self):
        job_name = "locked.json"
        job_path = self.queue_dir / job_name
        real_flock = fcntl.flock
        real_copy2 = shutil.copy2
        reader_attempted_sh = threading.Event()
        sh_attempts = 0
        copy_held_shared_lock = False

        def tracking_flock(fd, operation):
            nonlocal sh_attempts
            if operation == fcntl.LOCK_SH:
                sh_attempts += 1
                reader_attempted_sh.set()
            return real_flock(fd, operation)

        def checking_copy2(src, dst, *args, **kwargs):
            nonlocal copy_held_shared_lock
            with open(src) as check_file:
                with self.assertRaises(BlockingIOError):
                    real_flock(check_file.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
            copy_held_shared_lock = True
            return real_copy2(src, dst, *args, **kwargs)

        writer_file = open(job_path, "w")
        real_flock(writer_file.fileno(), fcntl.LOCK_EX)
        writer_file.write('{"job": "Dum')
        writer_file.flush()

        def release_writer():
            try:
                if not reader_attempted_sh.wait(timeout=2.0):
                    return
                writer_file.write('myJob", "id": 2}')
                writer_file.flush()
            finally:
                real_flock(writer_file.fileno(), fcntl.LOCK_UN)
                writer_file.close()

        writer = threading.Thread(target=release_writer)
        writer.start()
        try:
            with (
                patch.object(handler, "QUEUE_DIR", self.queue_dir),
                patch.object(handler, "logMessage", side_effect=self.logs.append),
                patch.object(handler.fcntl, "flock", side_effect=tracking_flock),
                patch.object(handler.shutil, "copy2", side_effect=checking_copy2),
                patch.object(handler.jobs, "DummyJob", _DummyJob, create=True),
            ):
                handler.process_job(job_name)
        finally:
            writer.join(timeout=2.0)

        self.assertTrue(reader_attempted_sh.is_set())
        self.assertGreaterEqual(sh_attempts, 1)
        self.assertTrue(copy_held_shared_lock)
        self.assertEqual(_DummyJob.ran, [{"job": "DummyJob", "id": 2}])
        self.assertFalse(any("retrying" in msg for msg in self.logs))

    def test_raises_after_retries_for_invalid_json(self):
        job_name = "corrupt.json"
        (self.queue_dir / job_name).write_text("{not valid json")
        sleep_calls: list[float] = []

        with (
            patch.object(handler, "QUEUE_DIR", self.queue_dir),
            patch.object(handler, "logMessage", side_effect=self.logs.append),
            patch.object(handler.time, "sleep", side_effect=sleep_calls.append),
            self.assertRaises(json.JSONDecodeError),
        ):
            handler.process_job(job_name)

        self.assertEqual(sleep_calls, [0.05] * 4)
        self.assertEqual(sum("Incomplete JSON" in msg for msg in self.logs), 4)
        self.assertFalse((self.queue_dir / f"PROCESSING_{job_name}").exists())


if __name__ == "__main__":
    unittest.main()
