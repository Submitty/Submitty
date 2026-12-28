#!/usr/bin/env python3

import os
import stat
import tempfile
import unittest
from unittest.mock import patch

from submitty_jobs.jobs import BulkUpload


class TestBulkUploadPermissions(unittest.TestCase):
    def setUp(self):
        self.tmp_dir = tempfile.TemporaryDirectory()
        self.job = BulkUpload(
            {
                "semester": "s26",
                "course": "csci1100",
                "timestamp": "2026_01_01_00_00_00",
                "g_id": "hw1",
                "filename": "exam.pdf",
                "is_qr": True,
            }
        )

    def tearDown(self):
        self.tmp_dir.cleanup()

    def test_add_permissions_missing_path_returns_safely(self):
        missing = os.path.join(self.tmp_dir.name, ".decoded_missing.tmp")
        self.job.add_permissions(missing, stat.S_IRGRP | stat.S_IWGRP)

    def test_add_permissions_propagates_permission_error(self):
        target = os.path.join(self.tmp_dir.name, "decoded.json")
        with open(target, "w", encoding="utf-8") as f:
            f.write("{}")

        with patch("submitty_jobs.jobs.os.chmod", side_effect=PermissionError("denied")):
            with self.assertRaises(PermissionError):
                self.job.add_permissions(target, stat.S_IRGRP | stat.S_IWGRP)

    def test_add_permissions_recursive_tolerates_disappearing_file(self):
        kept_file = os.path.join(self.tmp_dir.name, "kept.pdf")
        vanished_tmp = os.path.join(self.tmp_dir.name, ".decoded_vanished.tmp")
        with open(kept_file, "w", encoding="utf-8") as f:
            f.write("pdf")
        with open(vanished_tmp, "w", encoding="utf-8") as f:
            f.write("{}")
        os.chmod(kept_file, 0o600)

        real_stat = os.stat
        unlinked = False

        def stat_with_vanishing_tmp(path, *args, **kwargs):
            nonlocal unlinked
            if path == vanished_tmp and not unlinked:
                unlinked = True
                os.unlink(vanished_tmp)
            return real_stat(path, *args, **kwargs)

        with (
            patch(
                "submitty_jobs.jobs.os.walk",
                return_value=[(self.tmp_dir.name, [], [".decoded_vanished.tmp", "kept.pdf"])],
            ),
            patch("submitty_jobs.jobs.os.stat", side_effect=stat_with_vanishing_tmp),
        ):
            self.job.add_permissions_recursive(
                self.tmp_dir.name,
                stat.S_IRUSR | stat.S_IWUSR | stat.S_IXUSR,
                stat.S_IRUSR | stat.S_IWUSR | stat.S_IXUSR,
                stat.S_IRGRP | stat.S_IWGRP,
            )

        self.assertTrue(unlinked)
        self.assertFalse(os.path.exists(vanished_tmp))
        mode = stat.S_IMODE(os.stat(kept_file).st_mode)
        self.assertEqual(mode, 0o660)

    def test_add_permissions_skips_symlink_to_external_file(self):
        with tempfile.TemporaryDirectory() as external_dir:
            external_target = os.path.join(external_dir, "secret.txt")
            with open(external_target, "w", encoding="utf-8") as f:
                f.write("secret")
            os.chmod(external_target, 0o600)

            link_path = os.path.join(self.tmp_dir.name, "link.pdf")
            os.symlink(external_target, link_path)

            self.job.add_permissions(link_path, stat.S_IRGRP | stat.S_IWGRP)

            mode = stat.S_IMODE(os.stat(external_target).st_mode)
            self.assertEqual(mode, 0o600)

    def test_add_permissions_skips_dangling_symlink(self):
        missing_target = os.path.join(self.tmp_dir.name, "does_not_exist.pdf")
        dangling_link = os.path.join(self.tmp_dir.name, "dangling.pdf")
        os.symlink(missing_target, dangling_link)

        self.job.add_permissions(dangling_link, stat.S_IRGRP | stat.S_IWGRP)

    def test_add_permissions_updates_regular_owned_file(self):
        regular_file = os.path.join(self.tmp_dir.name, "regular.pdf")
        with open(regular_file, "w", encoding="utf-8") as f:
            f.write("pdf")
        os.chmod(regular_file, 0o600)

        self.job.add_permissions(regular_file, stat.S_IRGRP | stat.S_IWGRP)

        mode = stat.S_IMODE(os.stat(regular_file).st_mode)
        self.assertEqual(mode, 0o660)

    def test_add_permissions_repairs_unreadable_owned_file(self):
        unreadable_file = os.path.join(self.tmp_dir.name, "unreadable.pdf")
        with open(unreadable_file, "w", encoding="utf-8") as f:
            f.write("pdf")
        os.chmod(unreadable_file, 0o000)
        try:
            self.job.add_permissions(
                unreadable_file,
                stat.S_IRUSR | stat.S_IWUSR | stat.S_IRGRP | stat.S_IWGRP,
            )
            mode = stat.S_IMODE(os.stat(unreadable_file).st_mode)
            self.assertEqual(mode, 0o660)
        finally:
            if os.path.exists(unreadable_file):
                os.chmod(unreadable_file, 0o600)


if __name__ == "__main__":
    unittest.main()
