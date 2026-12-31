#!/usr/bin/env python3

import datetime
import json
import os
import stat
import tempfile
import threading
import unittest
from unittest import mock
from zoneinfo import ZoneInfo

from submitty_jobs import jobs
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

    def test_arm_late_day_flush_writes_marker_before_publication(self):
        with tempfile.TemporaryDirectory() as course_path:
            os.makedirs(os.path.join(course_path, "config"))
            marker = SyncCourseRepo._pending_late_day_flush_path(course_path)
            self.assertFalse(os.path.exists(marker))
            SyncCourseRepo._arm_late_day_flush(course_path)
            # Armed before config.json is rewritten, so an interruption between
            # publication and the DELETE always leaves a marker to retry from.
            self.assertTrue(os.path.exists(marker))

    def test_arm_then_complete_clears_the_marker(self):
        with tempfile.TemporaryDirectory() as course_path:
            os.makedirs(os.path.join(course_path, "config"))
            marker = SyncCourseRepo._pending_late_day_flush_path(course_path)
            SyncCourseRepo._arm_late_day_flush(course_path)
            with mock.patch.object(SyncCourseRepo, "_flush_late_day_cache") as flush:
                SyncCourseRepo._complete_pending_late_day_flush("f26", "sample", course_path)
            flush.assert_called_once_with("f26", "sample")
            self.assertFalse(os.path.exists(marker))

    def test_armed_marker_survives_a_failed_flush(self):
        with tempfile.TemporaryDirectory() as course_path:
            os.makedirs(os.path.join(course_path, "config"))
            marker = SyncCourseRepo._pending_late_day_flush_path(course_path)
            SyncCourseRepo._arm_late_day_flush(course_path)
            with mock.patch.object(
                SyncCourseRepo, "_flush_late_day_cache", side_effect=RuntimeError("db down")
            ):
                with self.assertRaisesRegex(RuntimeError, "db down"):
                    SyncCourseRepo._complete_pending_late_day_flush("f26", "sample", course_path)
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

    def _manifest_fixture(self, root, manifest):
        gdir = os.path.join(root, "hw1")
        os.makedirs(os.path.join(gdir, "autograder"), exist_ok=True)
        with open(os.path.join(gdir, "autograder", "config.json"), "w") as handle:
            json.dump({"testcases": []}, handle)
        job = SyncCourseRepo.__new__(SyncCourseRepo)
        return job._normalize_gradeable_manifest(manifest, "hw1", gdir, root)

    def test_provided_keys_records_settings_read_inside_the_literal(self):
        # Regression: provided_keys used to be snapshotted inside the returned
        # dict literal, which Python evaluates in source order, so every key
        # read further down that literal was missing and looked omitted.
        with tempfile.TemporaryDirectory() as root:
            g = self._manifest_fixture(
                root,
                {
                    "id": "hw1",
                    "title": "HW1",
                    "student_view": False,
                    "student_download": False,
                    "student_submit": False,
                    "team_assignment": True,
                    "limited_access_blind": 2,
                },
            )
            provided = set(g["provided_keys"])
            for key in (
                "title",
                "student_view",
                "student_download",
                "student_submit",
                "team_assignment",
                "limited_access_blind",
            ):
                self.assertIn(key, provided, f"{key} missing from provided_keys")
            # Explicit false values must register as provided, not as absent.
            self.assertFalse(g["student_view"])
            self.assertFalse(g["student_download"])

    def test_provided_keys_omits_settings_the_manifest_never_mentions(self):
        with tempfile.TemporaryDirectory() as root:
            g = self._manifest_fixture(root, {"id": "hw1"})
            provided = set(g["provided_keys"])
            for key in SyncCourseRepo._PRESERVED_SETTING_COLUMNS:
                self.assertNotIn(key, provided)

    def test_unusable_access_value_is_not_recorded_as_provided(self):
        # Regression: a key present but unreadable used to count as provided.
        # _to_bool then returned the permissive default and the preservation
        # pass skipped the key, so "student_view": null on an existing
        # gradeable published work the course had restricted.
        for bad in (None, "", "maybe", [], {}):
            with tempfile.TemporaryDirectory() as root:
                g = self._manifest_fixture(
                    root,
                    {
                        "id": "hw1",
                        "student_view": bad,
                        "student_download": bad,
                        "student_submit": bad,
                        "student_view_after_grades": bad,
                    },
                )
                provided = set(g["provided_keys"])
                for key in (
                    "student_view",
                    "student_download",
                    "student_submit",
                    "student_view_after_grades",
                ):
                    self.assertNotIn(key, provided, f"{key} counted as provided for {bad!r}")
                joined = " ".join(g["manifest_warnings"])
                self.assertIn("student_view", joined)
                self.assertIn("ignored invalid", joined)

    def test_unusable_anonymity_value_is_not_recorded_as_provided(self):
        # The same fault via _to_int would have fallen back to the unblinded
        # default, and an identity shown to a grader cannot be taken back.
        for bad in (None, 0, 7, "nope", -1):
            with tempfile.TemporaryDirectory() as root:
                g = self._manifest_fixture(
                    root,
                    {
                        "id": "hw1",
                        "instructor_blind": bad,
                        "limited_access_blind": bad,
                        "peer_blind": bad,
                    },
                )
                provided = set(g["provided_keys"])
                for key in ("instructor_blind", "limited_access_blind", "peer_blind"):
                    self.assertNotIn(key, provided, f"{key} counted as provided for {bad!r}")
                self.assertIn("ignored invalid", " ".join(g["manifest_warnings"]))

    def test_valid_access_and_anonymity_overrides_are_still_applied(self):
        # The guard must not swallow legitimate values, including the string
        # and numeric spellings _to_bool accepts.
        with tempfile.TemporaryDirectory() as root:
            g = self._manifest_fixture(
                root,
                {
                    "id": "hw1",
                    "student_view": "false",
                    "student_download": 0,
                    "student_submit": True,
                    "student_view_after_grades": "yes",
                    "instructor_blind": 2,
                    "peer_blind": "3",
                },
            )
            provided = set(g["provided_keys"])
            for key in (
                "student_view",
                "student_download",
                "student_submit",
                "student_view_after_grades",
                "instructor_blind",
                "peer_blind",
            ):
                self.assertIn(key, provided, f"{key} missing from provided_keys")
            self.assertFalse(g["student_view"])
            self.assertFalse(g["student_download"])
            self.assertTrue(g["student_submit"])
            self.assertTrue(g["student_view_after_grades"])
            self.assertEqual(g["instructor_blind"], 2)
            self.assertEqual(g["peer_blind"], 3)
            self.assertEqual(g["manifest_warnings"], [])

    def test_rejected_value_is_bounded_in_the_warning(self):
        # The manifest is repository-controlled and these warnings land in the
        # status file the site renders, so a huge value must not be copied in.
        with tempfile.TemporaryDirectory() as root:
            g = self._manifest_fixture(root, {"id": "hw1", "student_view": "x" * 5000})
            self.assertNotIn("student_view", set(g["provided_keys"]))
            joined = " ".join(g["manifest_warnings"])
            self.assertLess(len(joined), 200)
            self.assertIn("...", joined)

    def test_manifest_without_warnings_reports_none(self):
        with tempfile.TemporaryDirectory() as root:
            g = self._manifest_fixture(root, {"id": "hw1"})
            self.assertEqual(g["manifest_warnings"], [])

    def test_vcs_paths_must_stay_inside_the_repository(self):
        # Stored on the gradeable and later handed to the root-authorized
        # repository generator, which does not confine the paths it is given.
        for bad in ("../../etc", "/etc/passwd", "a/../../b", "../x/{$user_id}"):
            self.assertFalse(SyncCourseRepo._validate_vcs_path(bad), bad)
        for good in ("", "hw01/{$user_id}", "hw01/{$team_id}", "a/b-c_d.e"):
            self.assertTrue(SyncCourseRepo._validate_vcs_path(good), good)

    def test_room_seating_gradeable_id_must_be_an_id_not_a_path(self):
        # The site uses this value as a path component when locating seating
        # reports, so a repository must not be able to make it a path.
        for bad in ("../other_course", "a/b", "/etc", "--flag"):
            with self.assertRaisesRegex(RuntimeError, "valid gradeable id"):
                SyncCourseRepo._normalize_course_detail_setting(
                    "room_seating_gradeable_id", bad, ""
                )
        for good in ("", "hw01", "final_exam"):
            self.assertEqual(
                SyncCourseRepo._normalize_course_detail_setting(
                    "room_seating_gradeable_id", good, ""
                ),
                good,
            )

    def test_disabling_grade_inquiries_clears_the_per_component_flag(self):
        # Regression: with both flags stored true, a manifest setting only
        # "grade_inquiry_allowed": false had the per-component flag restored as
        # true underneath it. The upsert then violated
        # eg_grade_inquiry_allowed_true and rolled back the whole pull.
        values = {
            "grade_inquiry_allowed": False,
            "grade_inquiry_per_component_allowed": True,
        }
        SyncCourseRepo._apply_gradeable_invariants(values)
        self.assertFalse(values["grade_inquiry_per_component_allowed"])

    def test_enabled_grade_inquiries_keep_the_per_component_flag(self):
        values = {
            "grade_inquiry_allowed": True,
            "grade_inquiry_per_component_allowed": True,
        }
        SyncCourseRepo._apply_gradeable_invariants(values)
        self.assertTrue(values["grade_inquiry_per_component_allowed"])

    def test_invariants_clear_vcs_paths_when_the_feature_is_off(self):
        values = {
            "vcs": False,
            "vcs_partial_path": "hw1/{$user_id}",
            "vcs_host_type": 0,
            "using_subdirectory": False,
            "vcs_subdirectory": "src",
        }
        SyncCourseRepo._apply_gradeable_invariants(values)
        self.assertEqual(values["vcs_partial_path"], "")
        self.assertEqual(values["vcs_host_type"], -1)
        self.assertEqual(values["vcs_subdirectory"], "")

    def _invariants(self, **overrides):
        values = {
            "id": "hw1",
            "vcs": True,
            "vcs_host_type": 0,
            "vcs_partial_path": "",
            "vcs_subdirectory": "",
            "using_subdirectory": False,
            "team_assignment": False,
            "grade_inquiry_allowed": True,
            "grade_inquiry_per_component_allowed": True,
        }
        values.update(overrides)
        SyncCourseRepo._apply_gradeable_invariants(values)
        return values

    def test_repository_generation_is_queued_for_new_submitty_hosted_gradeables(self):
        # The site queues RunGenerateRepos alongside the build when it creates
        # one of these. Without it the gradeable exists but every student sees
        # "Your repository does not exist" until someone presses Generate
        # Repository by hand.
        self.assertEqual(
            SyncCourseRepo._repository_to_generate(
                {
                    "id": "hw1",
                    "vcs": True,
                    "vcs_host_type": 0,
                    "vcs_partial_path": "hw1/{$user_id}",
                    "team_assignment": False,
                }
            ),
            "hw1",
        )

    def test_generate_repos_rejects_a_nested_repository_name(self):
        # Why the sync skips these instead of queueing them: RunGenerateRepos
        # inherits CourseGradeableJob, whose validator refuses any name that is
        # not its own basename, so the daemon would drop the job and the pull
        # would report a success that generated nothing. If this job ever gets
        # its own validator, this test fails and the skip can go.
        with tempfile.TemporaryDirectory() as root:
            os.makedirs(os.path.join(root, "courses", "f19", "sample"))
            with mock.patch.object(jobs, "DATA_DIR", root):
                for name, expected in (("hw1", True), ("projects/hw1", False)):
                    with self.subTest(name=name):
                        job = jobs.RunGenerateRepos(
                            {
                                "job": "RunGenerateRepos",
                                "semester": "f19",
                                "course": "sample",
                                "gradeable": name,
                                "subdirectory": "",
                            }
                        )
                        self.assertEqual(job.validate_job_details(), expected)

    def test_write_json_atomic_does_not_reuse_a_fixed_staging_name(self):
        # Two writers to one destination sharing "<path>.tmp" meant the first
        # replace published a file the second was still filling.
        with tempfile.TemporaryDirectory() as root:
            destination = os.path.join(root, "course.json")
            squatter = destination + ".tmp"
            with open(squatter, "w") as handle:
                handle.write("another writer's half-written file")

            SyncCourseRepo._write_json_atomic(destination, {"a": 1})

            with open(destination) as handle:
                self.assertEqual(json.load(handle), {"a": 1})
            # The fixed name was not touched, so no second writer was clobbered.
            with open(squatter) as handle:
                self.assertEqual(handle.read(), "another writer's half-written file")

    def test_write_json_atomic_removes_its_staging_file_on_failure(self):
        with tempfile.TemporaryDirectory() as root:
            destination = os.path.join(root, "course.json")
            with mock.patch.object(jobs.json, "dump", side_effect=RuntimeError("boom")):
                with self.assertRaises(RuntimeError):
                    SyncCourseRepo._write_json_atomic(destination, {"a": 1})
            # Nothing consumes a staging file, so one left behind only piles up.
            self.assertEqual(os.listdir(root), [])

    def test_repository_generation_queue_filename_stays_flat(self):
        # A host-type-1 name such as "projects/hw1" put straight into the
        # filename made the atomic write fail on a directory that is not there,
        # after the gradeables had already been committed. An ordinary name
        # must still produce the filename the site writes.
        with tempfile.TemporaryDirectory() as root:
            queue_dir = os.path.join(root, "daemon_job_queue")
            os.makedirs(queue_dir)
            with mock.patch.object(jobs, "DATA_DIR", root):
                for name in ("hw1", "projects/hw1"):
                    SyncCourseRepo._queue_repository_generation("f19", "sample", name, "sub")
            written = sorted(os.listdir(queue_dir))
            self.assertEqual(
                written,
                [
                    "generate_repos__f19__sample__hw1.json",
                    "generate_repos__f19__sample__projects%2Fhw1.json",
                ],
            )
            with open(os.path.join(queue_dir, written[1])) as handle:
                payload = json.load(handle)
            # The job still acts on the real name, not the encoded one.
            self.assertEqual(payload["gradeable"], "projects/hw1")
            self.assertEqual(payload["job"], "RunGenerateRepos")
            self.assertEqual(payload["subdirectory"], "sub")

    def test_repository_generation_uses_the_configured_repository_name(self):
        # Host type 1 stores "<vcs_path>/{$user_id}", so the repository name is
        # not always the gradeable id.
        self.assertEqual(
            SyncCourseRepo._repository_to_generate(
                {
                    "id": "hw1",
                    "vcs": True,
                    "vcs_host_type": 1,
                    "vcs_partial_path": "shared-repo/{$user_id}",
                    "team_assignment": False,
                }
            ),
            "shared-repo",
        )

    def test_repository_generation_is_skipped_where_the_site_skips_it(self):
        base = {
            "id": "hw1",
            "vcs": True,
            "vcs_host_type": 0,
            "vcs_partial_path": "hw1/{$user_id}",
            "team_assignment": False,
        }
        cases = {
            "vcs off": {"vcs": False},
            "team gradeable": {"team_assignment": True, "vcs_partial_path": "hw1/{$team_id}"},
            "public github": {"vcs_host_type": 2, "vcs_partial_path": ""},
            "private github": {"vcs_host_type": 3, "vcs_partial_path": ""},
            "self hosted": {"vcs_host_type": 4, "vcs_partial_path": "https://example.com/r.git"},
        }
        for name, override in cases.items():
            with self.subTest(case=name):
                values = dict(base)
                values.update(override)
                self.assertIsNone(SyncCourseRepo._repository_to_generate(values))

    def test_turning_vcs_on_without_a_host_type_defaults_to_submitty_hosted(self):
        # A manifest with only {"vcs": true} leaves the host type to the stored
        # gradeable, which still holds the "off" sentinel. Writing -1 back with
        # vcs on saved a repository with no host.
        values = self._invariants(vcs_host_type=-1)
        self.assertEqual(values["vcs_host_type"], 0)
        self.assertEqual(values["vcs_partial_path"], "hw1/{$user_id}")

    def test_submitty_hosted_team_gradeables_get_the_team_placeholder(self):
        # The site substitutes {$team_id} for a team assignment; {$user_id}
        # resolves to nothing there, so the checkout points at no repository.
        values = self._invariants(team_assignment=True)
        self.assertEqual(values["vcs_partial_path"], "hw1/{$team_id}")

    def test_submitty_hosted_url_gradeables_use_the_user_placeholder(self):
        # Host type 1 is per-user even for a team assignment, matching
        # AdminGradeableController.
        values = self._invariants(vcs_host_type=1, team_assignment=True)
        self.assertEqual(values["vcs_partial_path"], "hw1/{$user_id}")

    def test_github_host_types_keep_an_empty_vcs_path(self):
        for host_type in (2, 3):
            with self.subTest(host_type=host_type):
                values = self._invariants(vcs_host_type=host_type)
                self.assertEqual(values["vcs_partial_path"], "")

    def test_a_supplied_vcs_path_is_not_replaced_by_the_default(self):
        values = self._invariants(vcs_partial_path="custom/{$user_id}")
        self.assertEqual(values["vcs_partial_path"], "custom/{$user_id}")

    def test_self_hosted_without_a_url_is_rejected_rather_than_defaulted(self):
        values = self._invariants(vcs_host_type=4)
        self.assertEqual(values["vcs_partial_path"], "")
        self.assertEqual(
            SyncCourseRepo._validate_merged_vcs_settings(values),
            "a self-hosted gradeable needs a vcs_partial_path",
        )

    def test_an_omitted_vcs_path_is_not_recorded_as_provided(self):
        # It has to stay unprovided so the stored path survives a partial
        # manifest; the default is only filled in after the merge.
        with tempfile.TemporaryDirectory() as root:
            g = self._manifest_fixture(root, {"id": "hw1", "vcs": True})
            self.assertNotIn("vcs_partial_path", g["provided_keys"])
            self.assertEqual(g["vcs_partial_path"], "")

    def test_vcs_paths_are_recorded_even_when_the_flag_is_omitted(self):
        # The stored gradeable may already have vcs on. Skipping the read left
        # a supplied path unrecorded, so preservation put the old one back and
        # the requested change was dropped without a word.
        with tempfile.TemporaryDirectory() as root:
            g = self._manifest_fixture(
                root,
                {
                    "id": "hw1",
                    "vcs_partial_path": "hw1/{$user_id}",
                    "vcs_subdirectory": "src",
                },
            )
            provided = set(g["provided_keys"])
            self.assertIn("vcs_partial_path", provided)
            self.assertIn("vcs_subdirectory", provided)

    def test_anonymity_rejects_boolean_and_fractional_values(self):
        # int() turns True into 1 and 1.5 into 1, which look like the valid
        # unblinded choice, so a malformed value used to silently unblind a
        # gradeable instead of taking the warning path.
        for bad in (True, False, 1.5, 2.7):
            with tempfile.TemporaryDirectory() as root:
                g = self._manifest_fixture(root, {"id": "hw1", "limited_access_blind": bad})
                self.assertNotIn(
                    "limited_access_blind", g["provided_keys"], f"{bad!r} counted as provided"
                )
                self.assertTrue(g["manifest_warnings"], f"{bad!r} produced no warning")

    def test_anonymity_still_accepts_whole_numbers(self):
        with tempfile.TemporaryDirectory() as root:
            for good in (2, 2.0, "2"):
                g = self._manifest_fixture(root, {"id": "hw1", "limited_access_blind": good})
                self.assertEqual(g["limited_access_blind"], 2, f"{good!r} rejected")
                self.assertIn("limited_access_blind", g["provided_keys"])

    def test_vcs_paths_are_accepted_by_normalization_and_judged_after_merge(self):
        # Normalization no longer rejects these: what they mean depends on the
        # host type, which a partial manifest may leave to the stored
        # gradeable. _validate_merged_vcs_settings decides once both are known.
        with tempfile.TemporaryDirectory() as root:
            g = self._manifest_fixture(
                root,
                {
                    "id": "hw1",
                    "vcs": True,
                    "vcs_host_type": 4,
                    "vcs_partial_path": "https://example.com/repo.git",
                },
            )
            self.assertEqual(g["vcs_partial_path"], "https://example.com/repo.git")
            self.assertIsNone(SyncCourseRepo._validate_merged_vcs_settings(g))

    def test_submitty_hosted_vcs_path_still_blocks_traversal(self):
        with tempfile.TemporaryDirectory() as root:
            g = self._manifest_fixture(
                root,
                {
                    "id": "hw1",
                    "vcs": True,
                    "vcs_host_type": 0,
                    "vcs_partial_path": "../../etc",
                },
            )
            error = SyncCourseRepo._validate_merged_vcs_settings(g)
            self.assertIsNotNone(error)
            self.assertIn("stay inside", error)

    def test_null_vcs_paths_are_not_recorded_as_provided(self):
        # Regression: str(None) is "None", which looks like a real relative
        # path, counted as provided, and so was written over the stored value.
        with tempfile.TemporaryDirectory() as root:
            g = self._manifest_fixture(
                root,
                {"id": "hw1", "vcs_partial_path": None, "vcs_subdirectory": None},
            )
            self.assertNotIn("vcs_partial_path", g["provided_keys"])
            self.assertNotIn("vcs_subdirectory", g["provided_keys"])
            self.assertNotEqual(g["vcs_partial_path"], "None")
            self.assertTrue(g["manifest_warnings"])

    def test_non_string_vcs_paths_are_rejected_with_a_warning(self):
        for bad in (5, True, [], {}):
            with tempfile.TemporaryDirectory() as root:
                g = self._manifest_fixture(root, {"id": "hw1", "vcs_partial_path": bad})
                self.assertNotIn("vcs_partial_path", g["provided_keys"], f"{bad!r}")
                self.assertTrue(g["manifest_warnings"], f"{bad!r}")

    def test_self_hosted_vcs_path_rejects_token_only_userinfo(self):
        # "https://TOKEN@host/repo.git" carries no colon, so the generic
        # credentials pattern misses it, but git still sends it as a Basic
        # credential and the clone command puts it in front of the class.
        for url in (
            "https://TOKEN@example.com/repo.git",
            "http://TOKEN@example.com/repo.git",
            "HTTPS://TOKEN@example.com/repo.git",
        ):
            with self.subTest(url=url):
                self.assertEqual(
                    SyncCourseRepo._validate_merged_vcs_settings(
                        {
                            "vcs": True,
                            "vcs_host_type": 4,
                            "vcs_partial_path": url,
                            "using_subdirectory": False,
                            "vcs_subdirectory": "",
                        }
                    ),
                    "vcs_partial_path must not contain a username or password",
                )

    def test_self_hosted_vcs_path_still_accepts_an_ssh_account_name(self):
        # An ssh account name is not a secret, and rejecting it would break the
        # ordinary way of pointing at a private repository.
        for url in ("ssh://git@example.com/repo.git", "git@example.com:owner/repo.git"):
            with self.subTest(url=url):
                self.assertIsNone(
                    SyncCourseRepo._validate_merged_vcs_settings(
                        {
                            "vcs": True,
                            "vcs_host_type": 4,
                            "vcs_partial_path": url,
                            "using_subdirectory": False,
                            "vcs_subdirectory": "",
                        }
                    )
                )

    def test_subdirectory_is_checked_even_when_vcs_is_off(self):
        # The invariants only clear this field when using_subdirectory is off,
        # so with the flag on and vcs off an unsafe value was stored untouched
        # and took effect as soon as vcs was turned on.
        for subdirectory in ("../../etc", "/etc/passwd"):
            with self.subTest(subdirectory=subdirectory):
                self.assertEqual(
                    SyncCourseRepo._validate_merged_vcs_settings(
                        {
                            "vcs": False,
                            "using_subdirectory": True,
                            "vcs_subdirectory": subdirectory,
                        }
                    ),
                    "vcs_subdirectory must stay inside the gradeable's repository",
                )

    def test_an_unused_subdirectory_is_still_not_checked_when_vcs_is_off(self):
        self.assertIsNone(
            SyncCourseRepo._validate_merged_vcs_settings(
                {"vcs": False, "using_subdirectory": False, "vcs_subdirectory": "../../etc"}
            )
        )

    def test_self_hosted_vcs_path_rejects_embedded_credentials(self):
        # This field is shown to students in the clone command and written to
        # the checkout log, so a credential here leaks to the whole class.
        error = SyncCourseRepo._validate_merged_vcs_settings(
            {
                "vcs": True,
                "vcs_host_type": 4,
                "vcs_partial_path": "https://user:token@example.com/repo.git",
                "using_subdirectory": False,
                "vcs_subdirectory": "",
            }
        )
        self.assertIsNotNone(error)
        self.assertIn("username or password", error)

    def test_self_hosted_vcs_path_accepts_a_credential_free_url(self):
        self.assertIsNone(
            SyncCourseRepo._validate_merged_vcs_settings(
                {
                    "vcs": True,
                    "vcs_host_type": 4,
                    "vcs_partial_path": "https://example.com/repo.git",
                    "using_subdirectory": False,
                    "vcs_subdirectory": "",
                }
            )
        )

    def test_vcs_settings_are_not_checked_when_vcs_is_off(self):
        self.assertIsNone(
            SyncCourseRepo._validate_merged_vcs_settings({"vcs": False, "vcs_partial_path": ""})
        )

    def test_empty_date_string_is_treated_as_omitted(self):
        # Regression: "" counted as provided, so the update path skipped
        # preservation and wrote the relative default, moving a stored
        # deadline every time a pull ran on a later day.
        with tempfile.TemporaryDirectory() as root:
            g = self._manifest_fixture(root, {"id": "hw1", "dates": {"submission_due_date": "   "}})
            self.assertNotIn("submission_due_date", g["provided_dates"])
            g = self._manifest_fixture(
                root, {"id": "hw1", "dates": {"submission_due_date": "2027-01-15 23:59:59"}}
            )
            self.assertIn("submission_due_date", g["provided_dates"])

    def test_preserved_setting_columns_cover_grading_anonymity(self):
        for key in ("instructor_blind", "limited_access_blind", "peer_blind"):
            self.assertIn(key, SyncCourseRepo._PRESERVED_SETTING_COLUMNS)

    def test_preserved_setting_columns_cover_every_course_owned_setting(self):
        # A re-pull used to write the manifest's defaults over anything the
        # manifest did not mention, so late days went back to 0, TA grading
        # back on and the TA instructions were blanked. Every column an update
        # writes that the course owns has to be preserved, not just access.
        for key in (
            "title",
            "instructions_url",
            "ta_instructions",
            "grader_assignment_method",
            "min_grading_group",
            "syllabus_bucket",
            "allow_custom_marks",
            "ta_grading",
            "late_days",
            "late_submission_allowed",
            "precision",
            "grade_inquiry_allowed",
            "grade_inquiry_per_component_allowed",
            "team_size_max",
            "has_due_date",
            "has_release_date",
        ):
            self.assertIn(key, SyncCourseRepo._PRESERVED_SETTING_COLUMNS, key)

    def test_preserved_setting_columns_exclude_repository_owned_state(self):
        # The repository layout owns the autograding config path, and teamness
        # cannot change on an existing gradeable at all.
        for key in ("autograding_config_path", "team_assignment"):
            self.assertNotIn(key, SyncCourseRepo._PRESERVED_SETTING_COLUMNS, key)

    def test_naive_manifest_dates_use_the_server_timezone(self):
        # A naive date means the course's wall time, the same as a date typed
        # into the site. Stamping it UTC moved every date by the server's
        # offset, so 23:59 became 18:59 in America/New_York.
        fallback = datetime.datetime(2026, 1, 1, tzinfo=datetime.timezone.utc)
        with mock.patch.object(
            SyncCourseRepo,
            "_server_timezone",
            classmethod(lambda cls: ZoneInfo("America/New_York")),
        ):
            parsed = SyncCourseRepo._parse_datetime("2027-01-15 23:59:59", fallback)
        self.assertEqual(parsed.hour, 23)
        self.assertEqual(parsed.minute, 59)
        self.assertEqual(
            parsed.utcoffset(), datetime.timedelta(hours=-5), "January is EST, not UTC"
        )

    def test_explicit_offsets_in_manifest_dates_are_kept(self):
        parsed = SyncCourseRepo._parse_datetime(
            "2027-01-15T23:59:59+05:30", datetime.datetime(2026, 1, 1, tzinfo=datetime.timezone.utc)
        )
        self.assertEqual(parsed.utcoffset(), datetime.timedelta(hours=5, minutes=30))

    def test_server_timezone_falls_back_to_the_site_default(self):
        with mock.patch.object(SyncCourseRepo, "_safe_read_json", staticmethod(lambda path: {})):
            self.assertEqual(str(SyncCourseRepo._server_timezone()), "America/New_York")
        with mock.patch.object(
            SyncCourseRepo,
            "_safe_read_json",
            staticmethod(lambda path: {"timezone": "Nowhere/Bad"}),
        ):
            self.assertEqual(str(SyncCourseRepo._server_timezone()), "America/New_York")
        with mock.patch.object(
            SyncCourseRepo,
            "_safe_read_json",
            staticmethod(lambda path: {"timezone": "Asia/Kolkata"}),
        ):
            self.assertEqual(str(SyncCourseRepo._server_timezone()), "Asia/Kolkata")

    def test_site_exported_gradeable_type_is_accepted(self):
        # "Electronic File" is the spelling Submitty's own "Download Gradeable
        # JSON" writes, so its export must not be rejected as unsupported.
        with tempfile.TemporaryDirectory() as root:
            for spelling in ("Electronic File", "electronic_file", "electronic", "0"):
                g = self._manifest_fixture(root, {"id": "hw1", "type": spelling})
                self.assertEqual(g["id"], "hw1")
            with self.assertRaisesRegex(RuntimeError, "Only electronic_file"):
                self._manifest_fixture(root, {"id": "hw1", "type": "Checkpoints"})

    def test_late_days_may_come_from_the_dates_block(self):
        # Gradeable::getDates() keeps late_days alongside the dates, so the
        # site's own export puts it there rather than in settings.
        with tempfile.TemporaryDirectory() as root:
            g = self._manifest_fixture(root, {"id": "hw1", "dates": {"late_days": 3}})
            self.assertEqual(g["late_days"], 3)
            self.assertIn("late_days", g["provided_keys"])
            g = self._manifest_fixture(root, {"id": "hw1"})
            self.assertEqual(g["late_days"], 0)
            self.assertNotIn("late_days", g["provided_keys"])

    def test_room_seating_gradeable_id_requires_a_generated_report(self):
        # getGradeableSeatingOptions() only offers gradeables that have a
        # seating report, and updateConfiguration() refuses anything else. A
        # repository must not be able to store what the UI would reject.
        with tempfile.TemporaryDirectory() as course_path:
            os.makedirs(os.path.join(course_path, "reports", "seating", "hw01"))
            self.assertEqual(
                SyncCourseRepo._normalize_course_detail_setting(
                    "room_seating_gradeable_id", "hw01", "", course_path
                ),
                "hw01",
            )
            with self.assertRaisesRegex(RuntimeError, "no seating report"):
                SyncCourseRepo._normalize_course_detail_setting(
                    "room_seating_gradeable_id", "does_not_exist", "", course_path
                )
            # Clearing the setting stays allowed.
            self.assertEqual(
                SyncCourseRepo._normalize_course_detail_setting(
                    "room_seating_gradeable_id", "", "", course_path
                ),
                "",
            )

    def test_gradeable_id_rejects_option_like_names(self):
        for bad in ("--clean", "-n", "--no-build", "-"):
            self.assertFalse(
                SyncCourseRepo._GRADEABLE_ID_PATTERN.match(bad), f"{bad} should be rejected"
            )
        for good in ("hw1", "repo_hw1", "HW-02", "a"):
            self.assertTrue(
                SyncCourseRepo._GRADEABLE_ID_PATTERN.match(good), f"{good} should be accepted"
            )

    def test_build_config_serializes_builds_for_one_course(self):
        # Regression: BUILD_<course>.sh regenerates and then sources a single
        # course-wide ASSIGNMENTS.txt, so two builds queued by one pull raced
        # and a gradeable was silently left unbuilt.
        with tempfile.TemporaryDirectory() as data_dir:
            course_dir = os.path.join(data_dir, "courses", "f25", "sample")
            os.makedirs(course_dir)
            trace = os.path.join(data_dir, "trace.txt")
            build_script = os.path.join(course_dir, "BUILD_sample.sh")
            with open(build_script, "w") as handle:
                handle.write(
                    "#!/bin/bash\n"
                    f'echo "enter $1" >> {trace}\n'
                    "sleep 0.2\n"
                    f'echo "leave $1" >> {trace}\n'
                )
            os.chmod(build_script, 0o700)
            for gradeable in ("hw1", "hw2"):
                os.makedirs(os.path.join(course_dir, "build", gradeable))

            def build(gradeable):
                jobs.BuildConfig(
                    {"semester": "f25", "course": "sample", "gradeable": gradeable}
                ).run_job()

            with mock.patch.object(jobs, "DATA_DIR", data_dir):
                threads = [
                    threading.Thread(target=build, args=(gradeable,))
                    for gradeable in ("hw1", "hw2")
                ]
                for thread in threads:
                    thread.start()
                for thread in threads:
                    thread.join()

            with open(trace) as handle:
                lines = [line.strip() for line in handle if line.strip()]
            self.assertEqual(len(lines), 4, lines)
            for first, second in (lines[0:2], lines[2:4]):
                self.assertEqual(
                    first.replace("enter ", ""),
                    second.replace("leave ", ""),
                    f"builds overlapped: {lines}",
                )

    def test_build_config_writes_the_build_output(self):
        with tempfile.TemporaryDirectory() as data_dir:
            course_dir = os.path.join(data_dir, "courses", "f25", "sample")
            os.makedirs(os.path.join(course_dir, "build", "hw1"))
            build_script = os.path.join(course_dir, "BUILD_sample.sh")
            with open(build_script, "w") as handle:
                handle.write('#!/bin/bash\necho "built $1"\n')
            os.chmod(build_script, 0o700)

            with mock.patch.object(jobs, "DATA_DIR", data_dir):
                jobs.BuildConfig(
                    {"semester": "f25", "course": "sample", "gradeable": "hw1"}
                ).run_job()

            output = os.path.join(course_dir, "build", "hw1", "build_script_output.txt")
            with open(output) as handle:
                self.assertEqual(handle.read().strip(), "built hw1")

    def test_write_json_atomic_gives_new_files_group_write(self):
        # Regression: a file the sync created inherited the daemon umask (644),
        # so the site, which reaches these through the course group, could not
        # rewrite a gradeable's form config.
        old_umask = os.umask(0o022)
        try:
            with tempfile.TemporaryDirectory() as d:
                path = os.path.join(d, "form_hw01.json")
                SyncCourseRepo._write_json_atomic(path, {"gradeable_id": "hw01"})
                mode = stat.S_IMODE(os.stat(path).st_mode)
                self.assertEqual(mode, 0o660, "new file mode was %o" % mode)
                self.assertTrue(mode & stat.S_IWGRP, "group write missing")
                self.assertFalse(os.path.exists(path + ".tmp"))
        finally:
            os.umask(old_umask)

    def test_write_json_atomic_keeps_an_existing_mode(self):
        old_umask = os.umask(0o022)
        try:
            with tempfile.TemporaryDirectory() as d:
                path = os.path.join(d, "config.json")
                with open(path, "w") as handle:
                    json.dump({"a": 1}, handle)
                os.chmod(path, 0o640)
                SyncCourseRepo._write_json_atomic(path, {"a": 2})
                self.assertEqual(stat.S_IMODE(os.stat(path).st_mode), 0o640)
                with open(path) as handle:
                    self.assertEqual(json.load(handle), {"a": 2})
        finally:
            os.umask(old_umask)
