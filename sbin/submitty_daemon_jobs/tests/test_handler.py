import fcntl
import json
import tempfile
import threading
import time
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
        retry_started = threading.Event()

        def record_log(message: str):
            self.logs.append(message)
            if "retrying" in message:
                retry_started.set()

        def finish_write():
            if not retry_started.wait(timeout=2.0):
                return
            with open(job_path, "w") as job_file:
                fcntl.flock(job_file.fileno(), fcntl.LOCK_EX)
                json.dump({"job": "DummyJob", "id": 1}, job_file)
                job_file.flush()
                fcntl.flock(job_file.fileno(), fcntl.LOCK_UN)

        writer = threading.Thread(target=finish_write)
        writer.start()
        with (
            patch.object(handler, "QUEUE_DIR", self.queue_dir),
            patch.object(handler, "logMessage", side_effect=record_log),
            patch.object(handler.jobs, "DummyJob", _DummyJob, create=True),
        ):
            handler.process_job(job_name)
        writer.join(timeout=2.0)

        self.assertEqual(_DummyJob.ran, [{"job": "DummyJob", "id": 1}])
        processing_path = self.queue_dir / f"PROCESSING_{job_name}"
        self.assertTrue(processing_path.exists())
        self.assertEqual(job_path.stat().st_mtime, processing_path.stat().st_mtime)
        self.assertTrue(any("retrying" in msg for msg in self.logs))

    def test_waits_for_exclusive_lock_without_retrying(self):
        job_name = "locked.json"
        job_path = self.queue_dir / job_name
        writer_file = open(job_path, "w")
        fcntl.flock(writer_file.fileno(), fcntl.LOCK_EX)
        writer_file.write('{"job": "Dum')
        writer_file.flush()

        def release_writer():
            time.sleep(0.08)
            writer_file.write('myJob", "id": 2}')
            writer_file.flush()
            fcntl.flock(writer_file.fileno(), fcntl.LOCK_UN)
            writer_file.close()

        writer = threading.Thread(target=release_writer)
        writer.start()
        with (
            patch.object(handler, "QUEUE_DIR", self.queue_dir),
            patch.object(handler, "logMessage", side_effect=self.logs.append),
            patch.object(handler.jobs, "DummyJob", _DummyJob, create=True),
        ):
            handler.process_job(job_name)
        writer.join()

        self.assertEqual(_DummyJob.ran, [{"job": "DummyJob", "id": 2}])
        self.assertFalse(any("retrying" in msg for msg in self.logs))

    def test_raises_after_retries_for_invalid_json(self):
        job_name = "corrupt.json"
        (self.queue_dir / job_name).write_text("{not valid json")

        with (
            patch.object(handler, "QUEUE_DIR", self.queue_dir),
            patch.object(handler, "logMessage", side_effect=self.logs.append),
            self.assertRaises(json.JSONDecodeError),
        ):
            handler.process_job(job_name)

        self.assertFalse((self.queue_dir / f"PROCESSING_{job_name}").exists())


if __name__ == "__main__":
    unittest.main()
