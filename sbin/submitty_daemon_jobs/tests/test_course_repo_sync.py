#!/usr/bin/env python3

import os
import tempfile
import unittest
from unittest import mock

from submitty_jobs.jobs import SyncCourseRepo


class TestCourseRepoSync(unittest.TestCase):
    def test_validate_branch_rejects_option_style_name(self):
        self.assertFalse(SyncCourseRepo._validate_branch("--upload-pack=/tmp/pwned"))

    def test_normalize_course_home_url_allows_empty_or_absolute_url(self):
        self.assertEqual(SyncCourseRepo._normalize_course_detail_setting("course_home_url", ""), "")
        self.assertEqual(
            SyncCourseRepo._normalize_course_detail_setting(
                "course_home_url", "https://example.com/course"
            ),
            "https://example.com/course",
        )

    def test_normalize_course_home_url_rejects_relative_url(self):
        with self.assertRaisesRegex(RuntimeError, "absolute URL"):
            SyncCourseRepo._normalize_course_detail_setting("course_home_url", "blank")

    def test_validate_branch_rejects_traversal_and_leading_slash(self):
        self.assertFalse(SyncCourseRepo._validate_branch("../../etc"))
        self.assertFalse(SyncCourseRepo._validate_branch("/main"))
        self.assertFalse(SyncCourseRepo._validate_branch(""))
        self.assertTrue(SyncCourseRepo._validate_branch("main"))
        self.assertTrue(SyncCourseRepo._validate_branch("release/v1.2"))

    def test_validate_subdirectory_rejects_traversal(self):
        self.assertFalse(SyncCourseRepo._validate_subdirectory("../secrets"))
        self.assertFalse(SyncCourseRepo._validate_subdirectory("courses/../../etc"))
        self.assertTrue(SyncCourseRepo._validate_subdirectory(""))
        self.assertTrue(SyncCourseRepo._validate_subdirectory("courses/cs1"))

    def test_validate_repo_url_accepts_network_transports(self):
        for url in (
            "https://github.com/owner/repo",
            "https://github.com/owner/repo.git",
            "http://gitlab.example.edu/cs1/course.git",
            "ssh://git@github.com/owner/repo.git",
            "git://example.com/repo.git",
            "git@github.com:owner/repo.git",
        ):
            with self.subTest(url=url):
                self.assertTrue(SyncCourseRepo._validate_repo_url(url))

    def test_validate_repo_url_rejects_local_and_command_transports(self):
        # "file://" and bare paths would expose any repository the daemon can
        # read, and "ext::" asks git to run a command.
        for url in (
            "file:///var/local/submitty/vcs/git/other_course",
            "/var/local/submitty/vcs/git/other_course",
            "./relative/repo",
            "ext::bash",
            "ext::sh -c id",
            "ftp://example.com/repo.git",
            "git@host:/absolute/path",
        ):
            with self.subTest(url=url):
                self.assertFalse(SyncCourseRepo._validate_repo_url(url))

    def test_validate_repo_url_rejects_option_style_and_whitespace(self):
        self.assertFalse(SyncCourseRepo._validate_repo_url("--upload-pack=/tmp/pwned"))
        self.assertFalse(SyncCourseRepo._validate_repo_url("https://exa mple.com/r.git"))

    def test_validate_repo_url_empty_depends_on_allow_empty(self):
        self.assertFalse(SyncCourseRepo._validate_repo_url(""))
        self.assertTrue(SyncCourseRepo._validate_repo_url("", allow_empty=True))

    def test_validate_repo_url_rejects_cleartext_credentials(self):
        # git turns userinfo into HTTP Basic credentials, so it may only ride on
        # a transport that encrypts them.
        self.assertFalse(SyncCourseRepo._validate_repo_url("http://user:pw@host/repo.git"))
        self.assertFalse(SyncCourseRepo._validate_repo_url("git://user:pw@host/repo.git"))
        self.assertTrue(SyncCourseRepo._validate_repo_url("https://user:pw@host/repo.git"))
        # A bare username carries no secret and stays allowed.
        self.assertTrue(SyncCourseRepo._validate_repo_url("http://user@host/repo.git"))
        self.assertTrue(SyncCourseRepo._validate_repo_url("ssh://git@github.com/owner/repo.git"))

    def test_normalize_course_detail_setting_rejects_null(self):
        # Config::setConfigValues() treats null as a missing required setting.
        with self.assertRaisesRegex(RuntimeError, "cannot be null"):
            SyncCourseRepo._normalize_course_detail_setting("course_name", None, "Sample")

    def test_normalize_course_detail_setting_keeps_the_stored_type(self):
        with self.assertRaisesRegex(RuntimeError, "must be a string"):
            SyncCourseRepo._normalize_course_detail_setting("course_name", 7, "Sample")
        with self.assertRaisesRegex(RuntimeError, "must be a boolean"):
            SyncCourseRepo._normalize_course_detail_setting("forum_enabled", "yes", True)
        with self.assertRaisesRegex(RuntimeError, "must be a number"):
            SyncCourseRepo._normalize_course_detail_setting("default_student_late_days", "3", 2)
        self.assertEqual(
            SyncCourseRepo._normalize_course_detail_setting("course_name", "Course 1", "Sample"),
            "Course 1",
        )
        self.assertEqual(
            SyncCourseRepo._normalize_course_detail_setting("default_student_late_days", 5, 2), 5
        )

    def test_clamp_gradeable_dates_orders_the_schedule(self):
        import datetime

        base = datetime.datetime(2026, 1, 1, tzinfo=datetime.timezone.utc)
        day = datetime.timedelta(days=1)
        clamped = SyncCourseRepo._clamp_gradeable_dates(
            {
                "ta_view_start_date": base + 5 * day,
                "grade_start_date": base,
                "grade_due_date": base,
                "grade_released_date": base,
                "submission_open_date": base + 2 * day,
                "submission_due_date": base,
                "team_lock_date": base + 9 * day,
                "grade_inquiry_start_date": base + 3 * day,
                "grade_inquiry_due_date": base,
            }
        )
        self.assertEqual(clamped["grade_start_date"], base + 5 * day)
        self.assertEqual(clamped["grade_due_date"], base + 5 * day)
        self.assertEqual(clamped["grade_released_date"], base + 5 * day)
        self.assertEqual(clamped["submission_due_date"], base + 2 * day)
        self.assertEqual(clamped["team_lock_date"], base + 2 * day)
        self.assertEqual(clamped["grade_inquiry_due_date"], base + 3 * day)

    def test_sanitize_sync_text_redacts_repo_url(self):
        url = "https://token@github.com/owner/repo.git"
        self.assertEqual(
            SyncCourseRepo._sanitize_sync_text(f"fatal: could not read {url}", url),
            "fatal: could not read <repo_url>",
        )

    def test_invalidate_late_day_cache_clears_marker_on_success(self):
        with tempfile.TemporaryDirectory() as course_path:
            os.makedirs(os.path.join(course_path, "config"))
            marker = SyncCourseRepo._pending_late_day_flush_path(course_path)
            with mock.patch.object(SyncCourseRepo, "_flush_late_day_cache") as flush:
                SyncCourseRepo._invalidate_late_day_cache("f26", "sample", course_path)
            flush.assert_called_once_with("f26", "sample")
            self.assertFalse(os.path.exists(marker))

    def test_invalidate_late_day_cache_keeps_marker_when_delete_fails(self):
        with tempfile.TemporaryDirectory() as course_path:
            os.makedirs(os.path.join(course_path, "config"))
            marker = SyncCourseRepo._pending_late_day_flush_path(course_path)
            with mock.patch.object(
                SyncCourseRepo, "_flush_late_day_cache", side_effect=RuntimeError("db down")
            ):
                with self.assertRaisesRegex(RuntimeError, "db down"):
                    SyncCourseRepo._invalidate_late_day_cache("f26", "sample", course_path)
            # The marker survives so the next pull must finish the invalidation
            # before it can report success.
            self.assertTrue(os.path.exists(marker))

    def test_complete_pending_late_day_flush_retries_then_clears(self):
        with tempfile.TemporaryDirectory() as course_path:
            os.makedirs(os.path.join(course_path, "config"))
            marker = SyncCourseRepo._pending_late_day_flush_path(course_path)
            with open(marker, "w", encoding="utf-8") as handle:
                handle.write("1")
            with mock.patch.object(SyncCourseRepo, "_flush_late_day_cache") as flush:
                SyncCourseRepo._complete_pending_late_day_flush("f26", "sample", course_path)
            flush.assert_called_once_with("f26", "sample")
            self.assertFalse(os.path.exists(marker))

    def test_complete_pending_late_day_flush_is_a_noop_without_marker(self):
        with tempfile.TemporaryDirectory() as course_path:
            os.makedirs(os.path.join(course_path, "config"))
            with mock.patch.object(SyncCourseRepo, "_flush_late_day_cache") as flush:
                SyncCourseRepo._complete_pending_late_day_flush("f26", "sample", course_path)
            flush.assert_not_called()

    def test_complete_pending_late_day_flush_propagates_repeated_failure(self):
        with tempfile.TemporaryDirectory() as course_path:
            os.makedirs(os.path.join(course_path, "config"))
            marker = SyncCourseRepo._pending_late_day_flush_path(course_path)
            with open(marker, "w", encoding="utf-8") as handle:
                handle.write("1")
            with mock.patch.object(
                SyncCourseRepo, "_flush_late_day_cache", side_effect=RuntimeError("db down")
            ):
                with self.assertRaisesRegex(RuntimeError, "db down"):
                    SyncCourseRepo._complete_pending_late_day_flush("f26", "sample", course_path)
            self.assertTrue(os.path.exists(marker))

    def test_resolve_within_accepts_paths_inside_the_checkout(self):
        with tempfile.TemporaryDirectory() as root:
            checkout = os.path.join(root, "checkout")
            inside = os.path.join(checkout, "gradeables", "hw1")
            os.makedirs(inside)
            # A plain subdirectory, and a symlink that stays inside, both pass.
            link = os.path.join(checkout, "alias")
            os.symlink(inside, link)
            self.assertEqual(
                SyncCourseRepo._resolve_within(checkout, inside, "gradeables/hw1"),
                os.path.realpath(inside),
            )
            self.assertEqual(
                SyncCourseRepo._resolve_within(checkout, link, "alias"),
                os.path.realpath(inside),
            )
            self.assertEqual(
                SyncCourseRepo._resolve_within(checkout, checkout, "checkout"),
                os.path.realpath(checkout),
            )

    def test_resolve_within_rejects_symlink_to_another_checkout(self):
        with tempfile.TemporaryDirectory() as root:
            checkout = os.path.join(root, "checkout")
            other = os.path.join(root, "other_course", "checkout")
            os.makedirs(checkout)
            os.makedirs(other)
            # The shape the review described: a repository commits "gradeables"
            # as a symlink into a different course's checkout.
            escaping = os.path.join(checkout, "gradeables")
            os.symlink(other, escaping)
            with self.assertRaisesRegex(RuntimeError, "escapes the repository checkout"):
                SyncCourseRepo._resolve_within(checkout, escaping, "gradeables")

    def test_resolve_within_rejects_traversal_out_of_the_checkout(self):
        with tempfile.TemporaryDirectory() as root:
            checkout = os.path.join(root, "checkout")
            os.makedirs(checkout)
            with self.assertRaisesRegex(RuntimeError, "escapes the repository checkout"):
                SyncCourseRepo._resolve_within(
                    checkout, os.path.join(checkout, "..", "etc"), "course.json"
                )

    def test_resolve_within_rejects_sibling_with_shared_prefix(self):
        with tempfile.TemporaryDirectory() as root:
            checkout = os.path.join(root, "checkout")
            sibling = os.path.join(root, "checkout_evil")
            os.makedirs(checkout)
            os.makedirs(sibling)
            # A plain string prefix test would wrongly accept this one.
            with self.assertRaisesRegex(RuntimeError, "escapes the repository checkout"):
                SyncCourseRepo._resolve_within(checkout, sibling, "gradeables")

    def test_late_day_settings_follow_the_site_policy(self):
        for key in ("default_hw_late_days", "default_student_late_days"):
            self.assertEqual(SyncCourseRepo._normalize_course_detail_setting(key, 0, 2), 0)
            self.assertEqual(SyncCourseRepo._normalize_course_detail_setting(key, 10000, 2), 10000)
            with self.assertRaisesRegex(RuntimeError, "between 0 and 10000"):
                SyncCourseRepo._normalize_course_detail_setting(key, -1, 2)
            with self.assertRaisesRegex(RuntimeError, "between 0 and 10000"):
                SyncCourseRepo._normalize_course_detail_setting(key, 10001, 2)
            with self.assertRaisesRegex(RuntimeError, "whole number"):
                SyncCourseRepo._normalize_course_detail_setting(key, 2.5, 2)
            with self.assertRaisesRegex(RuntimeError, "whole number"):
                SyncCourseRepo._normalize_course_detail_setting(key, True, 2)
