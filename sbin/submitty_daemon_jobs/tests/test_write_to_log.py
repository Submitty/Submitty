#!/usr/bin/env python3

import json
import multiprocessing
import os
import stat
import tempfile
import unittest
from unittest.mock import patch

from submitty_jobs import write_to_log


def _concurrent_writer(json_path, key, value):
    write_to_log.write_to_json(json_path, {key: value})


class TestWriteToJson(unittest.TestCase):
    def setUp(self):
        self.tmp_dir = tempfile.TemporaryDirectory()
        self.json_path = os.path.join(self.tmp_dir.name, "decoded.json")

    def tearDown(self):
        self.tmp_dir.cleanup()

    def test_initial_creation_and_permissions(self):
        data = {"filename": "exam.pdf", "is_qr": True, "exam_000.pdf": {"id": "alice"}}
        write_to_log.write_to_json(self.json_path, data)

        self.assertTrue(os.path.isfile(self.json_path))
        with open(self.json_path, "r", encoding="utf-8") as f:
            self.assertEqual(json.load(f), data)

        mode = stat.S_IMODE(os.stat(self.json_path).st_mode)
        self.assertEqual(mode, 0o660)
        self.assertEqual(os.listdir(self.tmp_dir.name), ["decoded.json"])

    def test_update_merges_existing_records(self):
        initial = {"filename": "a.pdf", "a_000.pdf": {"id": "alice", "page_count": 2}}
        write_to_log.write_to_json(self.json_path, initial)

        update = {"b_000.pdf": {"id": "bob", "page_count": 3}}
        write_to_log.write_to_json(self.json_path, update)

        with open(self.json_path, "r", encoding="utf-8") as f:
            loaded = json.load(f)

        self.assertEqual(
            loaded,
            {
                "filename": "a.pdf",
                "a_000.pdf": {"id": "alice", "page_count": 2},
                "b_000.pdf": {"id": "bob", "page_count": 3},
            },
        )
        self.assertEqual(os.listdir(self.tmp_dir.name), ["decoded.json"])

    def test_preserves_existing_permissions(self):
        initial = {"a_000.pdf": {"id": "alice"}}
        write_to_log.write_to_json(self.json_path, initial)
        os.chmod(self.json_path, 0o640)

        write_to_log.write_to_json(self.json_path, {"b_000.pdf": {"id": "bob"}})

        mode = stat.S_IMODE(os.stat(self.json_path).st_mode)
        self.assertEqual(mode, 0o640)

    def test_serialization_failure_preserves_original_and_cleans_temp_file(self):
        initial = {"a_000.pdf": {"id": "alice"}}
        write_to_log.write_to_json(self.json_path, initial)

        with self.assertRaises(TypeError):
            write_to_log.write_to_json(self.json_path, {"bad": object()})

        with open(self.json_path, "r", encoding="utf-8") as f:
            self.assertEqual(json.load(f), initial)
        self.assertEqual(os.listdir(self.tmp_dir.name), ["decoded.json"])

    def test_os_replace_failure_preserves_original_and_cleans_temp_file(self):
        initial = {"a_000.pdf": {"id": "alice"}}
        write_to_log.write_to_json(self.json_path, initial)

        with patch("submitty_jobs.write_to_log.os.replace", side_effect=OSError("replace failed")):
            with self.assertRaises(OSError):
                write_to_log.write_to_json(self.json_path, {"b_000.pdf": {"id": "bob"}})

        with open(self.json_path, "r", encoding="utf-8") as f:
            self.assertEqual(json.load(f), initial)
        self.assertEqual(os.listdir(self.tmp_dir.name), ["decoded.json"])

    def test_concurrent_writers_do_not_lose_records(self):
        num_writers = 8
        processes = [
            multiprocessing.Process(
                target=_concurrent_writer,
                args=(self.json_path, f"split_{i:03d}.pdf", {"id": f"user_{i}"}),
            )
            for i in range(num_writers)
        ]

        for proc in processes:
            proc.start()
        for proc in processes:
            proc.join(timeout=15)
            self.assertEqual(proc.exitcode, 0)

        with open(self.json_path, "r", encoding="utf-8") as f:
            loaded = json.load(f)

        for i in range(num_writers):
            self.assertEqual(loaded[f"split_{i:03d}.pdf"], {"id": f"user_{i}"})
        self.assertEqual(os.listdir(self.tmp_dir.name), ["decoded.json"])


if __name__ == "__main__":
    unittest.main()
