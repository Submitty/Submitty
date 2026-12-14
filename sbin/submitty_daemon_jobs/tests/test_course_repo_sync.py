#!/usr/bin/env python3

import unittest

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

    def test_sanitize_sync_text_redacts_repo_url(self):
        url = "https://token@github.com/owner/repo.git"
        self.assertEqual(
            SyncCourseRepo._sanitize_sync_text(f"fatal: could not read {url}", url),
            "fatal: could not read <repo_url>",
        )
