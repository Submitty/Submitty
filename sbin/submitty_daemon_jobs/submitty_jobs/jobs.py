"""
Module that contains all of the jobs that the Submitty Daemon can do
"""

from abc import ABC, abstractmethod
import os
import json
import re
from pathlib import Path
import shutil
import subprocess
import tempfile
import stat
import traceback
import datetime
import mimetypes
import zoneinfo
import docker
import requests
from urllib.parse import unquote, quote, quote_plus, urlparse
from tempfile import TemporaryDirectory

from . import regenerate_bulk_images
from . import bulk_qr_split
from . import bulk_upload_split
from . import generate_pdf_images
from . import INSTALL_DIR, DATA_DIR, CONFIG_PATH
from . import write_to_log as logger
from . import VERIFIED_ADMIN_USER

VENV_PATH = os.path.join(INSTALL_DIR, "venv", "bin", "python3")


class AbstractJob(ABC):
    """
    Abstract class that all jobs should extend from, creating a common
    interface that can be expected for all jobs
    """

    required_keys = []

    def __init__(self, job_details):
        self.job_details = job_details

    def has_required_keys(self):
        """
        Validates that the job_details contains all keys specified in
        the required_keys class variable, and that the values for them
        is not None
        """
        for key in self.required_keys:
            if key not in self.job_details or self.job_details[key] is None:
                return False
        return True

    def validate_job_details(self):
        """
        Checks to see if the passed in job details contain all
        necessary components to run the particular job.
        """
        return True

    @abstractmethod
    def run_job(self):
        pass

    def cleanup_job(self):  # noqa: B027
        pass


# pylint: disable=abstract-method
class CourseJob(AbstractJob):
    """
    Base class for jobs that involve operation for a course.
    This class validates that the job details includes a semester
    and course and that they are valid directories within Submitty
    """

    required_keys = ["semester", "course"]

    def validate_job_details(self):
        for key in ["semester", "course"]:
            if key not in self.job_details or self.job_details[key] is None:
                return False
            if self.job_details[key] in ["", ".", ".."]:
                return False
            if self.job_details[key] != os.path.basename(self.job_details[key]):
                return False
        test_path = Path(
            DATA_DIR, "courses", self.job_details["semester"], self.job_details["course"]
        )
        return test_path.exists()

    def cleanup_job(self):
        pass


# pylint: disable=abstract-method
class CourseGradeableJob(CourseJob):
    """
    Base class for jobs that involve a semester/course as well as a gradeable, validating
    that we have a gradeable within our job details, and that it's not empty nor just a
    dot or two dots.
    """

    required_keys = CourseJob.required_keys + ["gradeable"]

    def validate_job_details(self):
        if not super().validate_job_details():
            return False
        if "gradeable" not in self.job_details or self.job_details["gradeable"] is None:
            return False
        if self.job_details["gradeable"] != os.path.basename(self.job_details["gradeable"]):
            return False
        self.job_details["gradeable"] = os.path.basename(self.job_details["gradeable"])
        return self.job_details["gradeable"] not in ["", ".", ".."]


class RunAutoRainbowGrades(CourseJob):
    def run_job(self):

        semester = self.job_details["semester"]
        course = self.job_details["course"]
        source = self.job_details["source"]

        path = os.path.join(INSTALL_DIR, "sbin", "auto_rainbow_grades.py")
        debug_output = os.path.join(
            DATA_DIR, "courses", semester, course, "rainbow_grades", "auto_debug_output.txt"
        )

        try:
            with open(debug_output, "w") as file:
                subprocess.call(
                    [VENV_PATH, path, semester, course, source], stdout=file, stderr=file
                )
        except PermissionError:
            print("error, could not open " + file + " for writing")


class BuildConfig(CourseGradeableJob):
    def run_job(self):
        semester = self.job_details["semester"]
        course = self.job_details["course"]
        gradeable = self.job_details["gradeable"]

        build_script = os.path.join(DATA_DIR, "courses", semester, course, f"BUILD_{course}.sh")
        build_output = os.path.join(
            DATA_DIR, "courses", semester, course, "build", gradeable, "build_script_output.txt"
        )

        try:
            res = subprocess.run(
                [build_script, gradeable, "--clean"],
                stdout=subprocess.PIPE,
                stderr=subprocess.STDOUT,
            )
            with open(build_output, "w") as output_file:
                output_file.write(res.stdout.decode("ascii"))
        except PermissionError:
            print("error, could not open " + output_file + " for writing")


class RunGenerateRepos(CourseGradeableJob):
    def run_job(self):
        semester = self.job_details["semester"]
        course = self.job_details["course"]
        gradeable = self.job_details["gradeable"]
        subdirectory = self.job_details["subdirectory"]

        gen_script = os.path.join(INSTALL_DIR, "bin", "generate_repos.py")

        today = datetime.datetime.now()
        log_path = os.path.join(DATA_DIR, "logs", "vcs_generation")
        datestring = "{:04d}{:02d}{:02d}.txt".format(today.year, today.month, today.day)
        log_file_path = os.path.join(log_path, datestring)
        current_time = today.strftime("%m/%d/%Y, %H:%M:%S")
        try:
            with open(log_file_path, "a") as output_file:
                print("At time: " + current_time, file=output_file)
                output_file.flush()
                subprocess.run(
                    [
                        "sudo",
                        gen_script,
                        "--non-interactive",
                        semester,
                        course,
                        gradeable,
                        "--subdirectory",
                        subdirectory,
                    ],
                    stdout=output_file,
                    stderr=output_file,
                )
        except PermissionError:
            print("error, could not open " + output_file + " for writing")


class SyncCourseRepo(CourseJob):
    _BRANCH_PATTERN = re.compile(r"^[A-Za-z0-9._/-]+$")
    _SUBDIR_PATTERN = re.compile(r"^[A-Za-z0-9._/-]*$")

    # Same as a subdirectory, plus the placeholder characters the site expands
    # when it builds a student's repository path.
    _VCS_PATH_PATTERN = re.compile(r"^[A-Za-z0-9._/{}$-]*$")
    # A leading "-" would be consumed as an option by the assignment
    # generator's argparse, leaving no gradeable selector, so clean/build
    # instructions would apply to every form in the course. Shell quoting
    # does not help: argparse parses its own argv.
    _GRADEABLE_ID_PATTERN = re.compile(r"^[A-Za-z0-9_][A-Za-z0-9_-]*$")
    # Only network transports are accepted. "file://" and bare local paths would
    # let a course pull any git repository readable by the daemon, including
    # another course's data, and "ext::" hands git a command to run.
    _ALLOWED_REPO_SCHEMES = ("https://", "http://", "ssh://", "git://")
    # scp-style shorthand, e.g. git@github.com:owner/repo.git
    _SCP_LIKE_REPO_PATTERN = re.compile(r"^[A-Za-z0-9._-]+@[A-Za-z0-9._-]+:(?!/)[A-Za-z0-9._/~-]+$")
    # The site's "self-hosted" choice, which puts an external repository URL in
    # vcs_partial_path instead of a path inside the course's repositories.
    _VCS_HOST_TYPE_SUBMITTY = 0
    _VCS_HOST_TYPE_SUBMITTY_URL = 1
    _VCS_HOST_TYPE_SELF_HOSTED = 4
    # "user:password@host" in the authority of a scheme URL. Git turns this into
    # HTTP Basic credentials, which http:// would then send in clear text.
    _URL_CREDENTIALS_PATTERN = re.compile(r"^[A-Za-z][A-Za-z0-9+.-]*://[^/@]*:[^/@]*@")
    # Any userinfo at all on an http(s) URL. A bare "token@host" carries no
    # colon, so _URL_CREDENTIALS_PATTERN misses it even though git sends it as
    # a Basic credential. ssh://user@host is a plain account name, not a
    # secret, so this is deliberately limited to http and https.
    _HTTP_USERINFO_PATTERN = re.compile(r"^https?://[^/@]*@", re.IGNORECASE)
    # Git is given a deadline so that an unreachable or very slow remote cannot
    # hold a daemon worker open indefinitely.
    _GIT_TIMEOUT_SECONDS = 300
    # One ref for whichever branch is configured, so switching between branches
    # whose names nest (release -> release/v1) cannot hit a ref name collision.
    _SYNC_REF = "refs/submitty/course-repo-sync"
    _SYLLABUS_BUCKETS = {
        "homework",
        "assignment",
        "problem-set",
        "quiz",
        "test",
        "exam",
        "exercise",
        "lecture-exercise",
        "reading",
        "lab",
        "recitation",
        "worksheet",
        "project",
        "participation",
        "note",
        "none (for practice only)",
    }

    @staticmethod
    def _write_sync_status(status_path, status, message, **kwargs):
        payload = {
            "status": status,
            "message": message,
            "last_updated": datetime.datetime.now(datetime.timezone.utc).isoformat(),
        }
        payload.update(kwargs)
        os.makedirs(os.path.dirname(status_path), exist_ok=True)
        with open(status_path, "w", encoding="utf-8") as status_file:
            json.dump(payload, status_file, indent=4)

    @staticmethod
    def _safe_read_json(path):
        with open(path, "r", encoding="utf-8") as infile:
            return json.load(infile)

    @staticmethod
    def _validate_branch(branch):
        if branch == "":
            return False
        if ".." in branch or branch.startswith("/") or branch.startswith("-"):
            return False
        return SyncCourseRepo._BRANCH_PATTERN.match(branch) is not None

    @staticmethod
    def _validate_subdirectory(subdirectory):
        if ".." in subdirectory:
            return False
        return SyncCourseRepo._SUBDIR_PATTERN.match(subdirectory) is not None

    @staticmethod
    def _validate_vcs_path(path):
        # These are stored on the gradeable and later handed to the
        # root-authorized repository generator, which does not confine the
        # paths it is given. An absolute path or a traversal here would create
        # a student repository outside the course it belongs to.
        if ".." in path:
            return False
        if path.startswith("/"):
            return False
        return SyncCourseRepo._VCS_PATH_PATTERN.match(path) is not None

    @staticmethod
    def _validate_repo_url(repo_url, allow_empty=False):
        if repo_url == "":
            return allow_empty
        if any(ch.isspace() for ch in repo_url):
            return False
        if repo_url.startswith("-"):
            return False
        lowered = repo_url.lower()
        # A password may only ride on a URL that encrypts it.
        if SyncCourseRepo._URL_CREDENTIALS_PATTERN.match(repo_url) and not lowered.startswith(
            "https://"
        ):
            return False
        if any(lowered.startswith(scheme) for scheme in SyncCourseRepo._ALLOWED_REPO_SCHEMES):
            return True
        return SyncCourseRepo._SCP_LIKE_REPO_PATTERN.match(repo_url) is not None

    @staticmethod
    def _sanitize_sync_text(text, repo_url):
        if not isinstance(text, str):
            return text
        if repo_url == "":
            return text
        return text.replace(repo_url, "<repo_url>")

    @staticmethod
    def _write_json_atomic(path, obj):
        # os.replace swaps the inode, so the replacement would otherwise be left
        # with the daemon's umask and ownership. config.json is installed 660
        # PHP_USER:ta_www_group (sbin/create_course.sh), and losing that would
        # stop the site from ever saving course settings again.
        previous_stat = None
        if os.path.exists(path):
            previous_stat = os.stat(path)

        # A unique staging name per write. On one fixed "<path>.tmp" two
        # writers to the same destination share an inode: the first replace
        # publishes a file the second is still filling, and a shorter second
        # payload leaves the first one's trailing bytes behind as invalid JSON.
        # The ".tmp" suffix is what the job handler skips, so it is kept.
        directory = os.path.dirname(path) or "."
        handle, tmp_path = tempfile.mkstemp(
            dir=directory, prefix=f"{os.path.basename(path)}.", suffix=".tmp"
        )
        try:
            with os.fdopen(handle, "w", encoding="utf-8") as outfile:
                json.dump(obj, outfile, indent=4)
                outfile.write("\n")

            if previous_stat is not None:
                os.chmod(tmp_path, stat.S_IMODE(previous_stat.st_mode))
                try:
                    os.chown(tmp_path, previous_stat.st_uid, previous_stat.st_gid)
                except PermissionError:
                    # Not running as a user that may hand the file to another
                    # owner; the mode above still keeps group access intact.
                    pass
            else:
                # A file the sync creates has no mode to inherit, and the
                # daemon's umask would leave it without group write. The site
                # runs as PHP_USER and reaches these files through the course
                # group, so it could never rewrite a gradeable the sync created.
                os.chmod(tmp_path, SyncCourseRepo._NEW_FILE_MODE)

            os.replace(tmp_path, path)
        except Exception:
            # Nothing ever consumes a staging file, so one left behind by a
            # failure would only accumulate.
            try:
                os.unlink(tmp_path)
            except OSError:
                pass
            raise

    @staticmethod
    def _to_bool(value, default=False):
        if isinstance(value, bool):
            return value
        if isinstance(value, (int, float)):
            return value != 0
        if isinstance(value, str):
            lowered = value.strip().lower()
            if lowered in {"1", "true", "yes", "y", "on"}:
                return True
            if lowered in {"0", "false", "no", "n", "off"}:
                return False
        return default

    @staticmethod
    def _to_int(value, default=0):
        try:
            return int(value)
        except Exception:
            return default

    @staticmethod
    def _describe_bad_value(value):
        text = repr(value)
        if len(text) > SyncCourseRepo._MAX_WARNING_VALUE_CHARS:
            text = text[: SyncCourseRepo._MAX_WARNING_VALUE_CHARS] + "..."
        return text

    @staticmethod
    def _to_float(value, default=0.0):
        try:
            return float(value)
        except Exception:
            return default

    # Config.php reads this same key and falls back to the same zone, so a
    # naive date in a manifest means the same instant to the daemon and to the
    # site. Stamping naive values UTC instead would silently move every date by
    # the server's offset.
    _DEFAULT_TIMEZONE = "America/New_York"

    @classmethod
    def _server_timezone(cls):
        try:
            submitty_config = cls._safe_read_json(os.path.join(CONFIG_PATH, "submitty.json"))
        except Exception:
            submitty_config = {}
        name = submitty_config.get("timezone", cls._DEFAULT_TIMEZONE)
        if not isinstance(name, str) or name.strip() == "":
            name = cls._DEFAULT_TIMEZONE
        try:
            return zoneinfo.ZoneInfo(name)
        except Exception:
            return zoneinfo.ZoneInfo(cls._DEFAULT_TIMEZONE)

    @classmethod
    def _parse_datetime(cls, value, fallback):
        if value is None or value == "":
            return fallback
        if isinstance(value, datetime.datetime):
            parsed = value
        elif isinstance(value, (int, float)):
            parsed = datetime.datetime.fromtimestamp(value, tz=datetime.timezone.utc)
        elif isinstance(value, str):
            string_value = value.strip()
            if string_value.endswith("Z"):
                string_value = string_value[:-1] + "+00:00"
            parsed = None
            try:
                parsed = datetime.datetime.fromisoformat(string_value)
            except ValueError:
                for fmt in (
                    "%Y-%m-%d %H:%M:%S%z",
                    "%Y-%m-%d %H:%M:%S",
                    "%Y-%m-%dT%H:%M:%S%z",
                    "%Y-%m-%dT%H:%M:%S",
                ):
                    try:
                        parsed = datetime.datetime.strptime(string_value, fmt)
                        break
                    except ValueError:
                        continue
            if parsed is None:
                raise ValueError(f"Invalid datetime value '{value}'")
        else:
            raise ValueError(f"Unsupported datetime value type '{type(value)}'")

        if parsed.tzinfo is None:
            # A manifest that writes "2027-01-15 23:59:59" means that wall time
            # for the course, the same as a date typed into the site.
            parsed = parsed.replace(tzinfo=cls._server_timezone())
        return parsed

    @staticmethod
    def _json_or_dict(value):
        if value is None:
            return {}
        if isinstance(value, dict):
            return value
        return {}

    @staticmethod
    def _normalize_course_detail_setting(key, value, current=None, course_path=None):
        # Config::setConfigValues() treats a null as a missing required setting
        # and refuses to load the course, so a manifest must never be able to
        # blank one out. Keeping the value's type in step with what is already
        # stored also stops, say, a string landing in a boolean setting.
        if value is None:
            raise RuntimeError("value cannot be null")
        if isinstance(current, bool):
            if not isinstance(value, bool):
                raise RuntimeError("value must be a boolean")
        elif isinstance(current, (int, float)) and not isinstance(value, bool):
            if isinstance(value, bool) or not isinstance(value, (int, float)):
                raise RuntimeError("value must be a number")
        elif isinstance(current, str) and not isinstance(value, str):
            raise RuntimeError("value must be a string")
        elif isinstance(current, (list, dict)) and not isinstance(value, type(current)):
            raise RuntimeError(f"value must be a {type(current).__name__}")

        if key == "room_seating_gradeable_id":
            # ConfigurationController::updateConfiguration() only accepts a
            # gradeable that is actually eligible for seating, and the site uses
            # this value as a path component when it looks for seating reports,
            # so it must be an id rather than a path.
            if not isinstance(value, str):
                raise RuntimeError("room_seating_gradeable_id must be a string")
            if value == "":
                return value
            if SyncCourseRepo._GRADEABLE_ID_PATTERN.match(value) is None:
                raise RuntimeError("room_seating_gradeable_id must be a valid gradeable id")
            # Same eligibility test as getGradeableSeatingOptions(): the
            # gradeable must have a generated seating report. Without this a
            # repository could store an id the UI refuses outright, and the
            # seating page would then look for a directory that is not there.
            if course_path is not None:
                seating_dir = os.path.join(course_path, "reports", "seating", value)
                if not os.path.isdir(seating_dir):
                    raise RuntimeError(f"no seating report exists for gradeable '{value}'")
            return value
        if key == "course_home_url":
            if value == "":
                return ""
            if not isinstance(value, str):
                raise RuntimeError("course_home_url must be a string")
            parsed_url = urlparse(value)
            if parsed_url.scheme == "" or parsed_url.netloc == "":
                raise RuntimeError("course_home_url must be an absolute URL")
            return value
        if key in SyncCourseRepo._LATE_DAY_SETTINGS:
            # Same policy the supported configuration endpoint enforces
            # (ConfigurationController::updateConfiguration): a whole number
            # from 0 to 10000. Without this a repository could persist a value
            # the UI refuses, and the site would then load it as an integer.
            if isinstance(value, bool) or not isinstance(value, int):
                raise RuntimeError(f"{key} must be a whole number")
            if value < 0 or value > SyncCourseRepo._MAX_LATE_DAYS:
                raise RuntimeError(f"{key} must be between 0 and {SyncCourseRepo._MAX_LATE_DAYS}")
            return value
        return value

    @staticmethod
    def _course_connection_string(semester, course):
        database_config = SyncCourseRepo._safe_read_json(os.path.join(CONFIG_PATH, "database.json"))
        db_host = database_config["database_host"]
        db_port = database_config["database_port"]
        db_user = database_config["database_course_user"]
        db_pass = database_config["database_course_password"]
        db_name = f"submitty_{semester}_{course}"

        if os.path.isdir(db_host):
            return (
                f"postgresql://{quote_plus(db_user)}:{quote_plus(db_pass)}"
                f"@/{db_name}?host={quote_plus(db_host)}"
            )
        return (
            f"postgresql://{quote_plus(db_user)}:{quote_plus(db_pass)}"
            f"@{db_host}:{db_port}/{db_name}"
        )

    @staticmethod
    def _flush_late_day_cache(semester, course):
        # Mirrors ConfigurationController: cached late-day events hold a
        # remaining-days figure computed from the old default, and LateDays
        # trusts the cache instead of recalculating.
        from sqlalchemy import create_engine, text

        engine = create_engine(SyncCourseRepo._course_connection_string(semester, course))
        try:
            with engine.begin() as conn:
                conn.execute(text("DELETE FROM late_day_cache"))
        finally:
            engine.dispose()

    @staticmethod
    def _pending_late_day_flush_path(course_path):
        return os.path.join(course_path, "config", "course_repo_late_day_flush_pending")

    @classmethod
    def _arm_late_day_flush(cls, course_path):
        # Written before the new default is published, so there is no window in
        # which config.json holds the new value while no retry marker exists.
        # An interruption after this point always leaves the marker behind, and
        # the next pull must finish the invalidation before reporting success.
        marker_path = cls._pending_late_day_flush_path(course_path)
        with open(marker_path, "w", encoding="utf-8") as marker:
            marker.write("1")
            marker.flush()
            os.fsync(marker.fileno())

    @classmethod
    def _complete_pending_late_day_flush(cls, semester, course, course_path):
        # Run before any new work: an earlier pull may have published a default
        # whose invalidation never completed. If this raises, the sync fails
        # rather than reporting success over stale balances.
        marker_path = cls._pending_late_day_flush_path(course_path)
        if not os.path.exists(marker_path):
            return
        cls._flush_late_day_cache(semester, course)
        os.remove(marker_path)

    @staticmethod
    def _write_form_config(course_path, gradeable):
        due_date = gradeable["submission_due_date"].strftime("%Y-%m-%d %H:%M:%S%z")
        form_json = {
            "gradeable_id": gradeable["id"],
            "config_path": gradeable["autograding_config_path"],
            "date_due": due_date if gradeable["has_due_date"] else None,
            "upload_type": "repository" if gradeable["vcs"] else "upload file",
            "subdirectory": gradeable["vcs_subdirectory"],
            "using_subdirectory": gradeable["using_subdirectory"],
            "vcs_partial_path": gradeable["vcs_partial_path"],
        }
        form_dir = os.path.join(course_path, "config", "form")
        os.makedirs(form_dir, exist_ok=True)
        form_path = os.path.join(form_dir, f"form_{gradeable['id']}.json")
        SyncCourseRepo._write_json_atomic(form_path, form_json)

    @staticmethod
    def _queue_gradeable_rebuild(semester, course, gradeable_id):
        queue_file = os.path.join(
            DATA_DIR, "daemon_job_queue", f"{semester}__{course}__{gradeable_id}.json"
        )
        payload = {
            "job": "BuildConfig",
            "semester": semester,
            "course": course,
            "gradeable": gradeable_id,
        }
        SyncCourseRepo._write_json_atomic(queue_file, payload)

    @staticmethod
    def _queue_repository_generation(semester, course, repo_name, subdirectory):
        # A host-type-1 repository name may hold a directory separator, e.g.
        # "projects/hw1" from "projects/hw1/{$user_id}". Put that in a filename
        # unencoded and the write fails on a directory that does not exist,
        # after the gradeables have already been committed. Percent-encoding
        # keeps the component flat and leaves an ordinary name untouched, so it
        # still matches the filename the site would use. The name the job acts
        # on is the unencoded one in the payload.
        queue_name = quote(repo_name, safe="")
        queue_file = os.path.join(
            DATA_DIR,
            "daemon_job_queue",
            f"generate_repos__{semester}__{course}__{queue_name}.json",
        )
        payload = {
            "job": "RunGenerateRepos",
            "semester": semester,
            "course": course,
            "gradeable": repo_name,
            "subdirectory": subdirectory,
        }
        SyncCourseRepo._write_json_atomic(queue_file, payload)

    @classmethod
    def _repository_to_generate(cls, values):
        """Name the repository a newly created gradeable needs, or None.

        Mirrors AdminGradeableController, which generates repositories only for
        the two Submitty-hosted types and only for individual gradeables; team
        repositories are made when the teams are. The site stores
        "<repo name>/{$user_id}", so the name is that path without the
        placeholder it ends with.
        """
        if not values.get("vcs") or values.get("team_assignment"):
            return None
        if values.get("vcs_host_type") not in (
            cls._VCS_HOST_TYPE_SUBMITTY,
            cls._VCS_HOST_TYPE_SUBMITTY_URL,
        ):
            return None
        partial_path = values.get("vcs_partial_path", "")
        suffix = "/{$user_id}"
        if partial_path.endswith(suffix):
            partial_path = partial_path[: -len(suffix)]
        return partial_path or None

    @staticmethod
    def _resolve_within(boundary, candidate, description):
        # Every path the sync reads out of the checkout goes through here.
        # Checking the content root alone is not enough: a repository can commit
        # a symlink named "gradeables", "course.json" or an autograder config
        # directory, and each of those is resolved independently of the root.
        resolved_boundary = os.path.realpath(boundary)
        resolved = os.path.realpath(candidate)
        if os.path.commonpath([resolved_boundary, resolved]) != resolved_boundary:
            raise RuntimeError(f"{description} escapes the repository checkout")
        return resolved

    @staticmethod
    def _resolve_autograding_path(manifest, gradeable_dir, repo_content_root):
        repo_content_root = os.path.realpath(repo_content_root)
        explicit_path = manifest.get("autograding_config_path")
        if isinstance(explicit_path, str) and explicit_path.strip() != "":
            candidate = explicit_path.strip()
            if not os.path.isabs(candidate):
                candidate = os.path.normpath(os.path.join(gradeable_dir, candidate))
            return SyncCourseRepo._resolve_within(
                repo_content_root, candidate, "autograding_config_path"
            )

        default_candidates = [
            os.path.join(gradeable_dir, "autograder"),
            os.path.join(gradeable_dir, "config"),
            gradeable_dir,
        ]
        for candidate in default_candidates:
            if os.path.isdir(candidate):
                try:
                    return SyncCourseRepo._resolve_within(
                        repo_content_root, candidate, "autograding config directory"
                    )
                except RuntimeError:
                    continue
        raise RuntimeError("No autograding config directory found for gradeable")

    # Manifest date field -> electronic_gradeable / gradeable column.
    _DATE_COLUMNS = {
        "ta_view_start_date": "g_ta_view_start_date",
        "grade_start_date": "g_grade_start_date",
        "grade_due_date": "g_grade_due_date",
        "grade_released_date": "g_grade_released_date",
        "submission_open_date": "eg_submission_open_date",
        "submission_due_date": "eg_submission_due_date",
        "team_lock_date": "eg_team_lock_date",
        "grade_inquiry_start_date": "eg_grade_inquiry_start_date",
        "grade_inquiry_due_date": "eg_grade_inquiry_due_date",
    }

    # Student access policy the sync must not silently reset. Each of these
    # defaults to the permissive value, so writing the default for a manifest
    # that says nothing about them would lift a restriction the gradeable
    # already enforced. Restoring it later cannot undo the disclosure.
    # Mirrors the site's own late-day policy so both writers agree.
    _LATE_DAY_SETTINGS = ("default_hw_late_days", "default_student_late_days")
    _MAX_LATE_DAYS = 10000

    # A rejected value is echoed back in a warning, and those warnings are
    # written into the status file the site renders. The manifest is
    # repository-controlled, so the echo is bounded rather than copied whole.
    _MAX_WARNING_VALUE_CHARS = 80

    # Owner and group read/write, matching what create_course.sh installs for
    # config.json, so the site keeps access to anything the sync creates.
    _NEW_FILE_MODE = 0o660

    # Every column an update writes that the course, not the repository, owns.
    # The manifest's defaults are absolute values, not "leave alone" markers, so
    # writing them for a key the manifest never mentioned silently reverts
    # whatever the instructor set in the UI: late days go back to 0, TA grading
    # back on, a blinded gradeable back to unblinded. On an update the stored
    # value is read back for every key the manifest omitted, which is what keeps
    # "the course stays the source of truth for anything the repo is silent on"
    # true. Dates are handled separately because they are relative to now.
    # Excluded on purpose: eg_config_path, which the repository layout owns;
    # eg_team_assignment, which cannot change at all;
    # and eg_thread_ids, eg_has_discussion and eg_hidden_files, which an update
    # never writes.
    _PRESERVED_SETTING_COLUMNS = {
        "title": "g_title",
        "instructions_url": "g_instructions_url",
        "ta_instructions": "g_overall_ta_instructions",
        "grader_assignment_method": "g_grader_assignment_method",
        "min_grading_group": "g_min_grading_group",
        "syllabus_bucket": "g_syllabus_bucket",
        "allow_custom_marks": "g_allow_custom_marks",
        "team_size_max": "eg_max_team_size",
        "ta_grading": "eg_use_ta_grading",
        # Student access defaults to the permissive value, so writing the
        # default would lift a restriction the gradeable already enforced.
        "student_view": "eg_student_view",
        "student_view_after_grades": "eg_student_view_after_grades",
        "student_download": "eg_student_download",
        "student_submit": "eg_student_submit",
        "has_due_date": "eg_has_due_date",
        "has_release_date": "eg_has_release_date",
        "late_days": "eg_late_days",
        "late_submission_allowed": "eg_allow_late_submission",
        "precision": "eg_precision",
        "grade_inquiry_allowed": "eg_grade_inquiry_allowed",
        "grade_inquiry_per_component_allowed": "eg_grade_inquiry_per_component_allowed",
        # Grading anonymity belongs here for the same reason: these default to
        # the unblinded value, so a manifest that says nothing about them would
        # write that default over an existing blind setting. An identity already
        # shown to a grader cannot be taken back by restoring the setting later.
        "instructor_blind": "eg_instructor_blind",
        "limited_access_blind": "eg_limited_access_blind",
        "peer_blind": "eg_peer_blind",
        "vcs": "eg_is_repository",
        "vcs_partial_path": "eg_vcs_partial_path",
        "vcs_host_type": "eg_vcs_host_type",
        "using_subdirectory": "eg_using_subdirectory",
        "vcs_subdirectory": "eg_vcs_subdirectory",
    }

    @classmethod
    def _validate_merged_vcs_settings(cls, values):
        """Check the VCS fields once stored and manifest values are merged.

        Returns an error message, or None when the settings are usable. This
        runs after the merge because the meaning of vcs_partial_path depends on
        the host type, and a partial manifest may supply the path while the
        stored gradeable supplies the host type, or the other way round.
        """
        # Checked ahead of the vcs gate. _apply_gradeable_invariants only
        # clears this field when using_subdirectory is off, so with the flag on
        # and vcs off an unsafe value was stored untouched and took effect the
        # moment vcs was turned on.
        if values.get("using_subdirectory") and not cls._validate_vcs_path(
            values.get("vcs_subdirectory", "")
        ):
            return "vcs_subdirectory must stay inside the gradeable's repository"
        if not values.get("vcs"):
            return None
        partial_path = values.get("vcs_partial_path", "")
        if values.get("vcs_host_type") == cls._VCS_HOST_TYPE_SELF_HOSTED:
            if partial_path == "":
                return "a self-hosted gradeable needs a vcs_partial_path"
            # This field is not private. The submission page shows it to
            # students in the clone command and the checkout writes it to its
            # log, so a credential here is handed to the whole class. The
            # course repository URL may carry one; this may not.
            if cls._URL_CREDENTIALS_PATTERN.match(partial_path) or cls._HTTP_USERINFO_PATTERN.match(
                partial_path
            ):
                return "vcs_partial_path must not contain a username or password"
            if not cls._validate_repo_url(partial_path, allow_empty=False):
                return "vcs_partial_path must be an allowed repository URL"
        elif not cls._validate_vcs_path(partial_path):
            return "vcs_partial_path must stay inside the gradeable's repository"
        return None

    @classmethod
    def _apply_gradeable_invariants(cls, values):
        """Enforce the rules the database and the site both require.

        These have to run on the values that will actually be written, after
        omitted settings have been restored from the stored gradeable. Applying
        them during normalization is not enough: a manifest that turns grade
        inquiries off while saying nothing about the per-component flag would
        have the stored "true" restored underneath it, and the upsert then
        violates eg_grade_inquiry_allowed_true and rolls back the whole pull.
        """
        if not values.get("grade_inquiry_allowed"):
            values["grade_inquiry_per_component_allowed"] = False
        # A path only means anything while its feature is on, and the stored
        # flag may be what turned it on.
        if not values.get("vcs"):
            values["vcs_partial_path"] = ""
            values["vcs_host_type"] = -1
        else:
            # A manifest that only turns VCS on leaves the host type to the
            # stored gradeable, which still holds the "off" sentinel. Fall back
            # to the same Submitty-hosted default the site's form uses.
            if values.get("vcs_host_type", -1) < 0:
                values["vcs_host_type"] = 0
            # Only the Submitty-hosted types get a generated path; for GitHub
            # the site leaves it empty, and a self-hosted gradeable must carry
            # its own URL. See AdminGradeableController::shufflePostedData.
            if values["vcs_host_type"] in (
                cls._VCS_HOST_TYPE_SUBMITTY,
                cls._VCS_HOST_TYPE_SUBMITTY_URL,
            ) and not values.get("vcs_partial_path"):
                teamed = values["vcs_host_type"] == cls._VCS_HOST_TYPE_SUBMITTY and values.get(
                    "team_assignment"
                )
                owner = "{$team_id}" if teamed else "{$user_id}"
                values["vcs_partial_path"] = f"{values['id']}/{owner}"
        if not values.get("using_subdirectory"):
            values["vcs_subdirectory"] = ""
        return values

    @staticmethod
    def _unclamped_gradeable_dates(values):
        return dict(values)

    @staticmethod
    def _clamp_gradeable_dates(values):
        values = dict(values)
        if values["grade_start_date"] < values["ta_view_start_date"]:
            values["grade_start_date"] = values["ta_view_start_date"]
        if values["grade_due_date"] < values["grade_start_date"]:
            values["grade_due_date"] = values["grade_start_date"]
        if values["grade_released_date"] < values["grade_due_date"]:
            values["grade_released_date"] = values["grade_due_date"]
        if values["submission_due_date"] < values["submission_open_date"]:
            values["submission_due_date"] = values["submission_open_date"]
        if values["team_lock_date"] > values["submission_due_date"]:
            values["team_lock_date"] = values["submission_due_date"]
        if values["grade_inquiry_due_date"] < values["grade_inquiry_start_date"]:
            values["grade_inquiry_due_date"] = values["grade_inquiry_start_date"]
        return values

    def _normalize_gradeable_manifest(
        self, manifest, directory_name, gradeable_dir, repo_content_root
    ):
        if not isinstance(manifest, dict):
            raise RuntimeError("gradeable.json must be a JSON object")

        now = datetime.datetime.now(datetime.timezone.utc)
        tonight = now.replace(hour=23, minute=59, second=59, microsecond=0)
        if (tonight - now).total_seconds() < 12 * 60 * 60:
            tonight = tonight + datetime.timedelta(days=1)

        settings = self._json_or_dict(manifest.get("settings"))
        dates = self._json_or_dict(manifest.get("dates"))

        provided_keys = set()
        manifest_warnings = []

        def get_value(key, default=None):
            if key in settings or key in manifest:
                provided_keys.add(key)
            return settings.get(key, manifest.get(key, default))

        def supplied(key):
            return key in settings or key in manifest

        def raw_value(key):
            return settings.get(key, manifest.get(key))

        def get_bool(key, default):
            # A key counts as provided only when its value can be read as a
            # boolean. Marking an unusable value provided does double damage:
            # _to_bool falls back to the default here, and the preservation
            # pass then skips the key because it looks like the manifest
            # addressed it. A gradeable.json carrying "student_view": null
            # would publish work the course had restricted.
            if not supplied(key):
                return default
            raw = raw_value(key)
            coerced = self._to_bool(raw, None)
            if coerced is None:
                manifest_warnings.append(
                    f"ignored invalid {key} value {self._describe_bad_value(raw)}; "
                    "kept the existing setting"
                )
                return default
            provided_keys.add(key)
            return coerced

        def get_text(key, default):
            # A path has to arrive as a string. str() would turn None into
            # "None", which looks like a real relative path, counts as
            # provided, and so is written over the stored value.
            if not supplied(key):
                return default
            raw = raw_value(key)
            if not isinstance(raw, str):
                manifest_warnings.append(
                    f"ignored invalid {key} value {self._describe_bad_value(raw)}; "
                    "kept the existing setting"
                )
                return default
            provided_keys.add(key)
            return raw.strip()

        def get_choice(key, default, allowed):
            # Same rule for the anonymity settings. Falling back to the
            # unblinded default while claiming the manifest provided it would
            # reveal identities that the course had blinded, and an identity
            # already shown to a grader cannot be taken back.
            if not supplied(key):
                return default
            raw = raw_value(key)
            # int() would turn True into 1 and 1.5 into 1, both of which look
            # like the valid "unblinded" choice. That would take the warning
            # path away and write the default over a stored blind setting, so
            # reject anything that is not already a whole number.
            if isinstance(raw, bool) or (isinstance(raw, float) and not raw.is_integer()):
                coerced = None
            else:
                coerced = self._to_int(raw, None)
            if coerced not in allowed:
                manifest_warnings.append(
                    f"ignored invalid {key} value {self._describe_bad_value(raw)}; "
                    "kept the existing setting"
                )
                return default
            provided_keys.add(key)
            return coerced

        provided_dates = set()

        def get_late_days():
            # The site keeps late_days inside the dates block (Gradeable::
            # getDates()), so its own exported JSON puts it there rather than
            # in settings.
            if "late_days" in dates:
                provided_keys.add("late_days")
                return dates["late_days"]
            return get_value("late_days", 0)

        def get_date(key, fallback):
            raw = dates.get(key, manifest.get(key, None))
            # An empty string is not a date. Counting it as provided meant the
            # update path skipped preservation and wrote the relative default
            # instead, so a stored deadline moved every time a pull ran on a
            # later day. Treat it the same as an absent key.
            if isinstance(raw, str) and raw.strip() == "":
                raw = None
            if raw is not None:
                provided_dates.add(key)
            return self._parse_datetime(raw, fallback)

        gradeable_id = str(manifest.get("id", directory_name)).strip()
        if gradeable_id == "":
            raise RuntimeError("Gradeable id cannot be blank")
        if not self._GRADEABLE_ID_PATTERN.match(gradeable_id):
            raise RuntimeError(
                "Gradeable id must contain only letters, numbers, underscore, or hyphen"
            )

        # "Electronic File" is the spelling the site itself writes, both in
        # AdminGradeableController and in the file "Download Gradeable JSON"
        # produces, so a manifest exported from Submitty has to be accepted.
        gradeable_type = str(get_value("type", "electronic_file")).strip().lower()
        if gradeable_type not in {"electronic_file", "electronic file", "electronic", "0"}:
            raise RuntimeError(
                "Only electronic_file gradeables are currently supported by course repository sync"
            )

        syllabus_bucket = str(get_value("syllabus_bucket", "homework"))
        if syllabus_bucket not in self._SYLLABUS_BUCKETS:
            syllabus_bucket = "homework"

        ta_view_start_date = get_date("ta_view_start_date", tonight)
        grade_start_date = get_date("grade_start_date", tonight + datetime.timedelta(days=10))
        grade_due_date = get_date("grade_due_date", tonight + datetime.timedelta(days=14))
        grade_released_date = get_date("grade_released_date", tonight + datetime.timedelta(days=14))
        submission_open_date = get_date("submission_open_date", tonight)
        submission_due_date = get_date("submission_due_date", tonight + datetime.timedelta(days=7))
        team_lock_date = get_date("team_lock_date", tonight + datetime.timedelta(days=7))
        grade_inquiry_start_date = get_date(
            "grade_inquiry_start_date", tonight + datetime.timedelta(days=15)
        )
        grade_inquiry_due_date = get_date(
            "grade_inquiry_due_date", tonight + datetime.timedelta(days=21)
        )

        # Deliberately not clamped here. On an update the job first replaces
        # omitted dates with the stored schedule; clamping against the relative
        # defaults first would move dates the manifest set explicitly, and the
        # later clamp cannot undo that. _sync_gradeables clamps once it holds
        # the final set, for inserts and updates alike.
        clamped = self._unclamped_gradeable_dates(
            {
                "ta_view_start_date": ta_view_start_date,
                "grade_start_date": grade_start_date,
                "grade_due_date": grade_due_date,
                "grade_released_date": grade_released_date,
                "submission_open_date": submission_open_date,
                "submission_due_date": submission_due_date,
                "team_lock_date": team_lock_date,
                "grade_inquiry_start_date": grade_inquiry_start_date,
                "grade_inquiry_due_date": grade_inquiry_due_date,
            }
        )
        ta_view_start_date = clamped["ta_view_start_date"]
        grade_start_date = clamped["grade_start_date"]
        grade_due_date = clamped["grade_due_date"]
        grade_released_date = clamped["grade_released_date"]
        submission_open_date = clamped["submission_open_date"]
        submission_due_date = clamped["submission_due_date"]
        team_lock_date = clamped["team_lock_date"]
        grade_inquiry_start_date = clamped["grade_inquiry_start_date"]
        grade_inquiry_due_date = clamped["grade_inquiry_due_date"]

        # Read these whether or not the manifest also turns the feature on. The
        # flag may already be on in the stored gradeable, and skipping the read
        # left the supplied path unrecorded, so preservation put the old path
        # back and the requested change was silently dropped.
        # _apply_gradeable_invariants clears them if the merged flag is off.
        vcs = get_bool("vcs", False)
        # No default path here. What the site stores depends on the host type
        # and on teamness, and a partial manifest may leave either of those to
        # the stored gradeable, so the default is filled in after the merge.
        vcs_partial_path = get_text("vcs_partial_path", "")
        vcs_host_type_default = 0 if vcs else -1
        vcs_host_type = self._to_int(
            get_value("vcs_host_type", vcs_host_type_default), vcs_host_type_default
        )
        using_subdirectory = get_bool("using_subdirectory", False)
        vcs_subdirectory = get_text("vcs_subdirectory", "")
        # Deliberately not validated here. What these mean depends on the
        # activation flags and the host type, and a partial manifest supplies
        # only some of those; the rest come from the stored gradeable. Judging
        # them now rejects valid partial updates and lets invalid merged ones
        # through, so _validate_merged_vcs_settings does it once the merge is
        # complete.

        grade_inquiry_allowed = get_bool("grade_inquiry_allowed", False)
        grade_inquiry_per_component_allowed = get_bool("grade_inquiry_per_component_allowed", False)
        # The dependency between these two is settled by
        # _apply_gradeable_invariants once the stored values are merged in.

        autograding_config_path = self._resolve_autograding_path(
            manifest, gradeable_dir, repo_content_root
        )
        if not os.path.isfile(os.path.join(autograding_config_path, "config.json")):
            raise RuntimeError(
                f"Autograding config directory '{autograding_config_path}' is missing config.json"
            )

        grader_assignment_method = self._to_int(get_value("grader_assignment_method", 1), 1)
        if grader_assignment_method not in {0, 1, 2}:
            grader_assignment_method = 1

        min_grading_group = self._to_int(get_value("min_grading_group", 1), 1)
        if min_grading_group < 1:
            min_grading_group = 1
        if min_grading_group > 4:
            min_grading_group = 4

        instructor_blind = get_choice("instructor_blind", 1, {1, 2, 3})
        limited_access_blind = get_choice("limited_access_blind", 1, {1, 2, 3})
        peer_blind = get_choice("peer_blind", 3, {1, 2, 3})

        normalized = {
            "provided_dates": sorted(provided_dates),
            "id": gradeable_id,
            "title": str(get_value("title", gradeable_id)),
            "instructions_url": str(get_value("instructions_url", "")),
            "ta_instructions": str(get_value("ta_instructions", "")),
            "syllabus_bucket": syllabus_bucket,
            "grader_assignment_method": grader_assignment_method,
            "min_grading_group": min_grading_group,
            "allow_custom_marks": get_bool("allow_custom_marks", True),
            "ta_view_start_date": ta_view_start_date,
            "grade_start_date": grade_start_date,
            "grade_due_date": grade_due_date,
            "grade_released_date": grade_released_date,
            "submission_open_date": submission_open_date,
            "submission_due_date": submission_due_date,
            "team_lock_date": team_lock_date,
            "grade_inquiry_start_date": grade_inquiry_start_date,
            "grade_inquiry_due_date": grade_inquiry_due_date,
            "vcs": vcs,
            "using_subdirectory": using_subdirectory,
            "vcs_subdirectory": vcs_subdirectory,
            "vcs_partial_path": vcs_partial_path,
            "vcs_host_type": vcs_host_type,
            "team_assignment": get_bool("team_assignment", False),
            "team_size_max": max(1, self._to_int(get_value("team_size_max", 1), 1)),
            "ta_grading": get_bool("ta_grading", True),
            "student_view": get_bool("student_view", True),
            "student_view_after_grades": get_bool("student_view_after_grades", False),
            "student_download": get_bool("student_download", True),
            "student_submit": get_bool("student_submit", True),
            "has_due_date": get_bool("has_due_date", True),
            "has_release_date": get_bool("has_release_date", True),
            "late_days": min(self._MAX_LATE_DAYS, max(0, self._to_int(get_late_days(), 0))),
            "late_submission_allowed": get_bool("late_submission_allowed", True),
            "precision": max(0.0, self._to_float(get_value("precision", 0.5), 0.5)),
            "instructor_blind": instructor_blind,
            "limited_access_blind": limited_access_blind,
            "peer_blind": peer_blind,
            "grade_inquiry_allowed": grade_inquiry_allowed,
            "grade_inquiry_per_component_allowed": grade_inquiry_per_component_allowed,
            "discussion_thread_ids": json.dumps([]),
            "discussion_based": False,
            "hidden_files": "",
            "autograding_config_path": autograding_config_path,
        }

        # Capture this only now. A dict literal evaluates its values in source
        # order, so reading provided_keys inside the literal above snapshotted
        # the set before the get_value() calls in that same literal had run,
        # leaving it empty and making every preserved setting look omitted.
        normalized["provided_keys"] = sorted(provided_keys)
        normalized["manifest_warnings"] = manifest_warnings
        return normalized

    def _sync_gradeables(
        self,
        semester,
        course,
        course_path,
        gradeables_root,
        repo_content_root,
        checkout_path,
        warnings,
    ):
        try:
            from sqlalchemy import create_engine, text
        except Exception as exc:
            raise RuntimeError(
                f"Missing SQLAlchemy dependency required for gradeable sync: {exc}"
            ) from exc

        if not os.path.isdir(gradeables_root):
            return {"created": [], "updated": [], "synced": []}

        # A repository can commit "gradeables" as a symlink to another course's
        # checkout, so the directory being scanned is itself an input that has
        # to resolve inside this course's checkout.
        gradeables_root = self._resolve_within(checkout_path, gradeables_root, "gradeables")

        engine = create_engine(self._course_connection_string(semester, course))
        created = []
        updated = []
        synced = []
        touched = set()
        pending_side_effects = []

        insert_gradeable_sql = text("""
            INSERT INTO gradeable(
                g_id, g_title, g_instructions_url, g_overall_ta_instructions, g_gradeable_type,
                g_grader_assignment_method, g_ta_view_start_date, g_grade_start_date, g_grade_due_date,
                g_grade_released_date, g_min_grading_group, g_syllabus_bucket, g_allow_custom_marks
            ) VALUES (
                :id, :title, :instructions_url, :ta_instructions, 0,
                :grader_assignment_method, :ta_view_start_date, :grade_start_date, :grade_due_date,
                :grade_released_date, :min_grading_group, :syllabus_bucket, :allow_custom_marks
            )
        """)

        update_gradeable_sql = text("""
            UPDATE gradeable SET
                g_title=:title,
                g_instructions_url=:instructions_url,
                g_overall_ta_instructions=:ta_instructions,
                g_gradeable_type=0,
                g_grader_assignment_method=:grader_assignment_method,
                g_ta_view_start_date=:ta_view_start_date,
                g_grade_start_date=:grade_start_date,
                g_grade_due_date=:grade_due_date,
                g_grade_released_date=:grade_released_date,
                g_min_grading_group=:min_grading_group,
                g_syllabus_bucket=:syllabus_bucket,
                g_allow_custom_marks=:allow_custom_marks
            WHERE g_id=:id
        """)

        upsert_electronic_sql = text("""
            INSERT INTO electronic_gradeable(
                g_id, eg_config_path, eg_is_repository, eg_vcs_partial_path, eg_vcs_host_type,
                eg_team_assignment, eg_max_team_size, eg_team_lock_date, eg_use_ta_grading, eg_student_download,
                eg_student_view, eg_student_view_after_grades, eg_student_submit, eg_submission_open_date,
                eg_submission_due_date, eg_has_due_date, eg_late_days, eg_allow_late_submission, eg_precision,
                eg_grade_inquiry_allowed, eg_grade_inquiry_per_component_allowed, eg_grade_inquiry_due_date,
                eg_thread_ids, eg_has_discussion, eg_limited_access_blind, eg_peer_blind, eg_grade_inquiry_start_date,
                eg_hidden_files, eg_depends_on, eg_depends_on_points, eg_has_release_date, eg_vcs_subdirectory,
                eg_using_subdirectory, eg_instructor_blind, eg_release_notifications_sent
            ) VALUES (
                :id, :autograding_config_path, :vcs, :vcs_partial_path, :vcs_host_type,
                :team_assignment, :team_size_max, :team_lock_date, :ta_grading, :student_download,
                :student_view, :student_view_after_grades, :student_submit, :submission_open_date,
                :submission_due_date, :has_due_date, :late_days, :late_submission_allowed, :precision,
                :grade_inquiry_allowed, :grade_inquiry_per_component_allowed, :grade_inquiry_due_date,
                CAST(:discussion_thread_ids AS json), :discussion_based, :limited_access_blind, :peer_blind, :grade_inquiry_start_date,
                :hidden_files, NULL, NULL, :has_release_date, :vcs_subdirectory,
                :using_subdirectory, :instructor_blind, FALSE
            )
            ON CONFLICT (g_id) DO UPDATE SET
                eg_config_path=EXCLUDED.eg_config_path,
                eg_is_repository=EXCLUDED.eg_is_repository,
                eg_vcs_partial_path=EXCLUDED.eg_vcs_partial_path,
                eg_vcs_host_type=EXCLUDED.eg_vcs_host_type,
                -- eg_team_assignment is deliberately absent: teamness is applied
                -- on insert only. The site model forbids changing it, and
                -- submission and grading rows are keyed by team or by user to
                -- match, so a flip would strand existing work.
                eg_max_team_size=EXCLUDED.eg_max_team_size,
                eg_team_lock_date=EXCLUDED.eg_team_lock_date,
                eg_use_ta_grading=EXCLUDED.eg_use_ta_grading,
                eg_student_download=EXCLUDED.eg_student_download,
                eg_student_view=EXCLUDED.eg_student_view,
                eg_student_view_after_grades=EXCLUDED.eg_student_view_after_grades,
                eg_student_submit=EXCLUDED.eg_student_submit,
                eg_submission_open_date=EXCLUDED.eg_submission_open_date,
                eg_submission_due_date=EXCLUDED.eg_submission_due_date,
                eg_has_due_date=EXCLUDED.eg_has_due_date,
                eg_late_days=EXCLUDED.eg_late_days,
                eg_allow_late_submission=EXCLUDED.eg_allow_late_submission,
                eg_precision=EXCLUDED.eg_precision,
                eg_grade_inquiry_allowed=EXCLUDED.eg_grade_inquiry_allowed,
                eg_grade_inquiry_per_component_allowed=EXCLUDED.eg_grade_inquiry_per_component_allowed,
                eg_grade_inquiry_due_date=EXCLUDED.eg_grade_inquiry_due_date,
                eg_limited_access_blind=EXCLUDED.eg_limited_access_blind,
                eg_peer_blind=EXCLUDED.eg_peer_blind,
                eg_grade_inquiry_start_date=EXCLUDED.eg_grade_inquiry_start_date,
                eg_has_release_date=EXCLUDED.eg_has_release_date,
                eg_vcs_subdirectory=EXCLUDED.eg_vcs_subdirectory,
                eg_using_subdirectory=EXCLUDED.eg_using_subdirectory,
                eg_instructor_blind=EXCLUDED.eg_instructor_blind
        """)

        upsert_peer_panel_sql = text("""
            INSERT INTO peer_grading_panel(g_id, autograding, rubric, files, solution_notes, discussion)
            VALUES (:id, TRUE, TRUE, TRUE, TRUE, TRUE)
            ON CONFLICT (g_id) DO NOTHING
        """)

        ensure_component_sql = text("""
            INSERT INTO gradeable_component(
                g_id, gc_title, gc_ta_comment, gc_student_comment, gc_lower_clamp, gc_default,
                gc_max_value, gc_upper_clamp, gc_is_text, gc_is_peer, gc_order, gc_page,
                gc_is_itempool_linked, gc_itempool
            )
            SELECT :id, '', '', '', 0, 0, 0, 0, FALSE, FALSE, 0, 0, FALSE, ''
            WHERE NOT EXISTS (SELECT 1 FROM gradeable_component WHERE g_id = :id)
        """)

        # AdminGradeableController::genBlankComponent() gives every electronic
        # gradeable's blank component a "No Credit" mark. Without one, the
        # site's component query aggregates a bare NULL instead of a mark list,
        # and rendering the gradeable list raises "Trying to access array offset
        # on value of type null" for the whole course.
        ensure_component_mark_sql = text("""
            INSERT INTO gradeable_component_mark(gc_id, gcm_points, gcm_note, gcm_publish, gcm_order)
            SELECT gc.gc_id, 0, 'No Credit', FALSE, 0
            FROM gradeable_component gc
            WHERE gc.g_id = :id
              AND NOT EXISTS (
                  SELECT 1 FROM gradeable_component_mark m WHERE m.gc_id = gc.gc_id
              )
        """)

        try:
            with engine.begin() as conn:
                existing_gradeables = {
                    row[0] for row in conn.execute(text("SELECT g_id FROM gradeable"))
                }
                for entry in sorted(os.scandir(gradeables_root), key=lambda item: item.name):
                    if not entry.is_dir():
                        continue

                    try:
                        gradeable_dir = self._resolve_within(
                            checkout_path, entry.path, f"gradeables/{entry.name}"
                        )
                    except RuntimeError as exc:
                        warnings.append(f"gradeables/{entry.name} was skipped: {exc}")
                        continue

                    manifest_path = os.path.join(gradeable_dir, "gradeable.json")
                    if not os.path.isfile(manifest_path):
                        warnings.append(f"gradeables/{entry.name} is missing gradeable.json")
                        continue

                    try:
                        manifest_path = self._resolve_within(
                            checkout_path,
                            manifest_path,
                            f"gradeables/{entry.name}/gradeable.json",
                        )
                        manifest = self._safe_read_json(manifest_path)
                        gradeable = self._normalize_gradeable_manifest(
                            manifest,
                            entry.name,
                            gradeable_dir,
                            repo_content_root,
                        )
                    except Exception as exc:
                        warnings.append(f"gradeables/{entry.name} could not be processed: {exc}")
                        continue

                    provided_dates = set(gradeable.pop("provided_dates"))
                    provided_keys = set(gradeable.pop("provided_keys"))
                    for message in gradeable.pop("manifest_warnings"):
                        warnings.append(f"gradeables/{entry.name}: {message}")

                    if gradeable["id"] in touched:
                        warnings.append(
                            f"Duplicate gradeable id '{gradeable['id']}' encountered; skipping duplicate entry."
                        )
                        continue
                    touched.add(gradeable["id"])

                    exists = gradeable["id"] in existing_gradeables
                    if exists:
                        # The sync only understands electronic gradeables. Treating
                        # a numeric or checkpoint gradeable that happens to share an
                        # id as an update would silently retype it and attach
                        # electronic metadata to a record that cannot carry it.
                        stored_type = conn.execute(
                            text("SELECT g_gradeable_type FROM gradeable WHERE g_id = :id"),
                            {"id": gradeable["id"]},
                        ).scalar()
                        if stored_type is not None and int(stored_type) != 0:
                            warnings.append(
                                f"gradeables/{entry.name} matches existing non-electronic "
                                f"gradeable '{gradeable['id']}'; skipped."
                            )
                            touched.discard(gradeable["id"])
                            continue

                        # A manifest that says nothing about a date must not move
                        # it: the defaults are relative to now, so re-pulling the
                        # same commit would otherwise walk the dates forward.
                        omitted = [
                            field for field in self._DATE_COLUMNS if field not in provided_dates
                        ]
                        if omitted:
                            columns = ", ".join(
                                f"{self._DATE_COLUMNS[field]} AS {field}" for field in omitted
                            )
                            stored_dates = (
                                conn.execute(
                                    text(
                                        f"SELECT {columns} FROM gradeable "
                                        "LEFT JOIN electronic_gradeable USING (g_id) "
                                        "WHERE g_id = :id"
                                    ),
                                    {"id": gradeable["id"]},
                                )
                                .mappings()
                                .first()
                            )
                            if stored_dates is not None:
                                for field in omitted:
                                    if stored_dates[field] is not None:
                                        gradeable[field] = stored_dates[field]

                        # Same rule for every other setting the course owns: a
                        # manifest that does not mention late days, TA grading,
                        # instructions or anonymity must leave what the
                        # instructor set alone rather than write the default
                        # over it.
                        omitted_settings = [
                            field
                            for field in self._PRESERVED_SETTING_COLUMNS
                            if field not in provided_keys
                        ]
                        if omitted_settings:
                            setting_columns = ", ".join(
                                f"{self._PRESERVED_SETTING_COLUMNS[field]} AS {field}"
                                for field in omitted_settings
                            )
                            stored_settings = (
                                conn.execute(
                                    text(
                                        f"SELECT {setting_columns} FROM gradeable "
                                        "LEFT JOIN electronic_gradeable USING (g_id) "
                                        "WHERE g_id = :id"
                                    ),
                                    {"id": gradeable["id"]},
                                )
                                .mappings()
                                .first()
                            )
                            if stored_settings is not None:
                                for field in omitted_settings:
                                    if stored_settings[field] is not None:
                                        gradeable[field] = stored_settings[field]

                        # Teamness cannot change on an existing gradeable. The
                        # site model forbids it outright, and submission and
                        # grading rows are keyed by team or by user to match, so
                        # flipping it strands the existing work.
                        stored_team = conn.execute(
                            text(
                                "SELECT eg_team_assignment FROM electronic_gradeable "
                                "WHERE g_id = :id"
                            ),
                            {"id": gradeable["id"]},
                        ).scalar()
                        if stored_team is not None:
                            if "team_assignment" in provided_keys and bool(stored_team) != bool(
                                gradeable["team_assignment"]
                            ):
                                warnings.append(
                                    f"gradeables/{entry.name} cannot change team_assignment on "
                                    f"existing gradeable '{gradeable['id']}'; kept the current value."
                                )
                            gradeable["team_assignment"] = stored_team

                    # One clamp, over the dates that will actually be written.
                    gradeable.update(
                        self._clamp_gradeable_dates(
                            {field: gradeable[field] for field in self._DATE_COLUMNS}
                        )
                    )
                    # Likewise one invariant pass, over the merged values.
                    self._apply_gradeable_invariants(gradeable)

                    vcs_error = self._validate_merged_vcs_settings(gradeable)
                    if vcs_error is not None:
                        warnings.append(f"gradeables/{entry.name} skipped: {vcs_error}")
                        touched.discard(gradeable["id"])
                        continue

                    if exists:
                        conn.execute(update_gradeable_sql, gradeable)
                    else:
                        conn.execute(insert_gradeable_sql, gradeable)
                        existing_gradeables.add(gradeable["id"])

                    conn.execute(upsert_electronic_sql, gradeable)
                    conn.execute(upsert_peer_panel_sql, gradeable)
                    conn.execute(ensure_component_sql, gradeable)
                    conn.execute(ensure_component_mark_sql, gradeable)

                    pending_side_effects.append(gradeable)

                    if exists:
                        updated.append(gradeable["id"])
                    else:
                        created.append(gradeable["id"])
                    synced.append(gradeable["id"])
        finally:
            engine.dispose()

        # Only reached once the transaction above has committed. Writing these
        # earlier would leave form configs on disk, and BuildConfig jobs queued,
        # for gradeables a rollback removed from the database.
        created_ids = set(created)
        for gradeable in pending_side_effects:
            self._write_form_config(course_path, gradeable)
            self._queue_gradeable_rebuild(semester, course, gradeable["id"])
            # Only for gradeables this pull created. Re-running it on every
            # pull would queue a generation job for every VCS gradeable in the
            # course each time, and the site does not do it on update either:
            # an instructor who turns VCS on afterwards uses Generate
            # Repository, exactly as they do through the gradeable form.
            if gradeable["id"] not in created_ids:
                continue
            repo_name = self._repository_to_generate(gradeable)
            if repo_name is None:
                continue
            # RunGenerateRepos inherits CourseGradeableJob, whose validator
            # refuses any name that is not its own basename, so a nested name
            # is thrown away by the daemon and the pull would report a success
            # that generated nothing. The site's own form and its Generate
            # Repository button cannot make these repositories either, so say
            # what did not happen rather than widen the job's contract here.
            if "/" in repo_name:
                warnings.append(
                    f"gradeables/{gradeable['id']}: repositories were not generated for "
                    f"'{repo_name}' because the repository name contains a '/'; "
                    "use Generate Repository once the name is a single path segment."
                )
                continue
            self._queue_repository_generation(
                semester,
                course,
                repo_name,
                gradeable["vcs_subdirectory"] if gradeable["using_subdirectory"] else "",
            )

        return {
            "created": sorted(created),
            "updated": sorted(updated),
            "synced": sorted(synced),
        }

    def run_job(self):
        semester = self.job_details["semester"]
        course = self.job_details["course"]

        course_path = os.path.join(DATA_DIR, "courses", semester, course)
        config_path = os.path.join(course_path, "config", "config.json")
        repo_root = os.path.join(course_path, "course_repo")
        checkout_path = os.path.join(repo_root, "checkout")
        status_path = os.path.join(course_path, "config", "course_repo_sync_status.json")
        log_path = os.path.join(repo_root, "sync.log")
        os.makedirs(repo_root, exist_ok=True)

        log_lines = []

        git_env = dict(os.environ)
        # Never block on a credential or host-key prompt: without a terminal git
        # would otherwise wait forever behind the timeout below.
        git_env["GIT_TERMINAL_PROMPT"] = "0"
        git_env["GIT_ALLOW_PROTOCOL"] = "https:http:ssh:git"
        git_env.setdefault("GIT_SSH_COMMAND", "ssh -oBatchMode=yes")

        def run_and_log(command, display_command=None, allow_failure=False):
            shown_command = display_command if display_command is not None else command
            log_lines.append(f"$ {' '.join(shown_command)}")
            try:
                result = subprocess.run(
                    command,
                    stdout=subprocess.PIPE,
                    stderr=subprocess.STDOUT,
                    text=True,
                    env=git_env,
                    timeout=self._GIT_TIMEOUT_SECONDS,
                )
            except subprocess.TimeoutExpired as exc:
                raise RuntimeError(
                    f"Command timed out after {self._GIT_TIMEOUT_SECONDS}s: "
                    f"{' '.join(shown_command)}"
                ) from exc
            if result.stdout:
                log_lines.append(self._sanitize_sync_text(result.stdout.rstrip(), repo_url))
            if result.returncode != 0 and not allow_failure:
                raise RuntimeError(f"Command failed: {' '.join(shown_command)}")
            return result

        try:
            self._complete_pending_late_day_flush(semester, course, course_path)

            course_json = self._safe_read_json(config_path)
            course_details = course_json.get("course_details", {})
            if not isinstance(course_details, dict):
                raise RuntimeError("config/config.json course_details must be a JSON object")
            repo_url = str(course_details.get("course_repo_url", "")).strip()
            branch = str(course_details.get("course_repo_branch", "main")).strip() or "main"
            subdirectory = (
                str(course_details.get("course_repo_subdirectory", "")).strip().strip("/")
            )

            if repo_url == "":
                raise RuntimeError("Course repository URL is not set")
            if not self._validate_repo_url(repo_url):
                raise RuntimeError("Course repository URL is invalid")
            if not self._validate_branch(branch):
                raise RuntimeError("Course repository branch is invalid")
            if not self._validate_subdirectory(subdirectory):
                raise RuntimeError("Course repository subdirectory is invalid")

            git_path = shutil.which("git") or "/usr/bin/git"
            if os.path.isdir(os.path.join(checkout_path, ".git")):
                set_url_result = run_and_log(
                    [git_path, "-C", checkout_path, "remote", "set-url", "origin", repo_url],
                    [git_path, "-C", checkout_path, "remote", "set-url", "origin", "<repo_url>"],
                    allow_failure=True,
                )
                if set_url_result.returncode != 0:
                    run_and_log(
                        [git_path, "-C", checkout_path, "remote", "add", "origin", repo_url],
                        [git_path, "-C", checkout_path, "remote", "add", "origin", "<repo_url>"],
                    )
                run_and_log(
                    [
                        git_path,
                        "-C",
                        checkout_path,
                        "fetch",
                        "--force",
                        "origin",
                        f"+refs/heads/{branch}:{self._SYNC_REF}",
                    ]
                )
                run_and_log([git_path, "-C", checkout_path, "checkout", "--detach", self._SYNC_REF])
                run_and_log([git_path, "-C", checkout_path, "reset", "--hard", self._SYNC_REF])
                run_and_log([git_path, "-C", checkout_path, "clean", "-fd"])
            else:
                if os.path.exists(checkout_path):
                    shutil.rmtree(checkout_path, ignore_errors=True)
                run_and_log(
                    [
                        git_path,
                        "clone",
                        "--branch",
                        branch,
                        "--single-branch",
                        repo_url,
                        checkout_path,
                    ],
                    [
                        git_path,
                        "clone",
                        "--branch",
                        branch,
                        "--single-branch",
                        "<repo_url>",
                        checkout_path,
                    ],
                )

            repo_content_root = (
                os.path.join(checkout_path, subdirectory) if subdirectory else checkout_path
            )
            if not os.path.isdir(repo_content_root):
                raise RuntimeError(
                    "Configured repository subdirectory does not exist in the pulled repository"
                )
            # The subdirectory cannot contain "..", but a symlink committed to the
            # repository could still point the content root outside the checkout,
            # and every later containment check is measured against this root.
            repo_content_root = self._resolve_within(
                checkout_path, repo_content_root, "Configured repository subdirectory"
            )

            warnings = []
            updated_course_keys = []
            late_days_changed = False

            course_manifest = os.path.join(repo_content_root, "course.json")
            if os.path.isfile(course_manifest):
                course_manifest = self._resolve_within(
                    checkout_path, course_manifest, "course.json"
                )
                manifest_json = self._safe_read_json(course_manifest)
                if not isinstance(manifest_json, dict):
                    raise RuntimeError("course.json must be a JSON object")
                manifest_course_details = self._json_or_dict(manifest_json.get("course_details"))
                if len(manifest_course_details) == 0:
                    # Allow top-level format as a convenience for the course repository manifest.
                    manifest_course_details = manifest_json
                if not isinstance(manifest_course_details, dict):
                    raise RuntimeError("course.json must be a JSON object")
                if len(manifest_course_details) == 0:
                    warnings.append(
                        "course.json is missing course_details; skipped applying course settings."
                    )
                else:
                    allowed_keys = set(course_details.keys())
                    protected_keys = {
                        "course_repo_url",
                        "course_repo_branch",
                        "course_repo_subdirectory",
                    }
                    for key, value in manifest_course_details.items():
                        if key in allowed_keys and key not in protected_keys:
                            try:
                                normalized = self._normalize_course_detail_setting(
                                    key, value, course_details.get(key), course_path
                                )
                                if (
                                    key == "default_student_late_days"
                                    and normalized != course_details.get(key)
                                ):
                                    late_days_changed = True
                                course_json["course_details"][key] = normalized
                                updated_course_keys.append(key)
                            except RuntimeError as exc:
                                warnings.append(f"Skipped invalid course setting '{key}': {exc}")
                    if late_days_changed:
                        self._arm_late_day_flush(course_path)
                    if len(updated_course_keys) > 0:
                        self._write_json_atomic(config_path, course_json)
                    if late_days_changed:
                        self._complete_pending_late_day_flush(semester, course, course_path)
            else:
                warnings.append("Repository does not contain course.json at the configured root.")

            gradeables_root = os.path.join(repo_content_root, "gradeables")
            gradeable_sync_info = self._sync_gradeables(
                semester,
                course,
                course_path,
                gradeables_root,
                repo_content_root,
                checkout_path,
                warnings,
            )

            commit_result = run_and_log(
                [git_path, "-C", checkout_path, "rev-parse", "--short", "HEAD"]
            )
            commit = commit_result.stdout.strip()

            if len(warnings) > 0:
                self._write_sync_status(
                    status_path,
                    "warning",
                    "Repository pulled with warnings.",
                    commit=commit,
                    warnings=warnings,
                    updated_course_keys=sorted(set(updated_course_keys)),
                    synced_gradeables=gradeable_sync_info["synced"],
                    created_gradeables=gradeable_sync_info["created"],
                    updated_gradeables=gradeable_sync_info["updated"],
                )
            else:
                self._write_sync_status(
                    status_path,
                    "success",
                    "Repository pulled successfully.",
                    commit=commit,
                    updated_course_keys=sorted(set(updated_course_keys)),
                    synced_gradeables=gradeable_sync_info["synced"],
                    created_gradeables=gradeable_sync_info["created"],
                    updated_gradeables=gradeable_sync_info["updated"],
                )
        except Exception as exc:
            sanitized_error = self._sanitize_sync_text(
                str(exc), repo_url if "repo_url" in locals() else ""
            )
            self._write_sync_status(status_path, "error", sanitized_error)
            log_lines.append(f"ERROR: {sanitized_error}")
        finally:
            with open(log_path, "a", encoding="utf-8") as logfile:
                logfile.write("\n".join(log_lines))
                if len(log_lines) > 0:
                    logfile.write("\n")


class RunLichen(CourseGradeableJob):
    def run_job(self):
        semester = self.job_details["semester"]
        course = self.job_details["course"]
        gradeable = self.job_details["gradeable"]
        # We cast to an int to prevent malicious json files from containing invalid path components
        config_id = int(self.job_details["config_id"])
        config_data = self.job_details["config_data"]

        # error checking
        # prevent backwards crawling
        if ".." in semester or ".." in course or ".." in gradeable:
            print('Error: Invalid path component ".." in string')
            return

        # paths
        lichen_dir = os.path.join(DATA_DIR, "courses", semester, course, "lichen")
        config_path = os.path.join(lichen_dir, gradeable, str(config_id))
        data_path = os.path.join(DATA_DIR, "courses")

        with open(os.path.join(config_path, "config.json"), "w") as file:
            json.dump(config_data, file, indent=4)

        # run Lichen
        subprocess.call(["/usr/local/submitty/Lichen/bin/run_lichen.sh", config_path, data_path])


class DeleteLichenResult(CourseGradeableJob):
    def run_job(self):
        semester = self.job_details["semester"]
        course = self.job_details["course"]
        gradeable = self.job_details["gradeable"]
        config_id = int(self.job_details["config_id"])

        lichen_dir = os.path.join(DATA_DIR, "courses", semester, course, "lichen")

        # error checking
        # prevent against backwards crawling
        if ".." in semester or ".." in course or ".." in gradeable:
            print('invalid path component ".." in string')
            return

        if not os.path.isdir(lichen_dir):
            return

        # delete the config directory
        shutil.rmtree(os.path.join(lichen_dir, gradeable, str(config_id)), ignore_errors=True)

        # if there are no other configs in this gradeable directory, remove it
        if len(os.listdir(os.path.join(lichen_dir, gradeable))) == 0:
            shutil.rmtree(os.path.join(lichen_dir, gradeable))


class BulkUpload(CourseJob):
    required_keys = CourseJob.required_keys + ["timestamp", "g_id", "filename", "is_qr"]

    def add_permissions(self, item, perms):
        if os.getuid() == os.stat(item).st_uid:
            os.chmod(item, os.stat(item).st_mode | perms)

    def add_permissions_recursive(self, top_dir, root_perms, dir_perms, file_perms):
        for root, dirs, files in os.walk(top_dir):
            self.add_permissions(root, root_perms)
            for d in dirs:
                self.add_permissions(os.path.join(root, d), dir_perms)
            for f in files:
                self.add_permissions(os.path.join(root, f), file_perms)

    def run_job(self):
        semester = self.job_details["semester"]
        course = self.job_details["course"]
        timestamp = self.job_details["timestamp"]
        gradeable_id = self.job_details["g_id"]
        filename = self.job_details["filename"]
        is_qr = self.job_details["is_qr"]

        if is_qr and ("qr_prefix" not in self.job_details or "qr_suffix" not in self.job_details):
            msg = "did not pass in qr prefix or suffix"
            print(msg)
            return

        use_ocr = False
        if is_qr:
            qr_prefix = unquote(unquote(self.job_details["qr_prefix"]))
            qr_suffix = unquote(unquote(self.job_details["qr_suffix"]))
            use_ocr = self.job_details["use_ocr"]
        else:
            if "num" not in self.job_details:
                msg = "Did not pass in the number to divide " + filename + " by"
                print(msg)
                return
            num = self.job_details["num"]

        today = datetime.datetime.now()
        log_path = os.path.join(DATA_DIR, "logs", "bulk_uploads")
        log_file_path = os.path.join(
            log_path, "{:04d}{:02d}{:02d}.txt".format(today.year, today.month, today.day)
        )

        pid = os.getpid()
        log_msg = (
            "Process " + str(pid) + ": Starting to split " + filename + " on " + timestamp + ". "
        )
        if is_qr:
            log_msg += (
                "QR bulk upload job, QR Prefx: '" + qr_prefix + "', QR Suffix: '" + qr_suffix + "'"
            )
        else:
            log_msg += "Normal bulk upload job, pages per PDF: " + str(num)

        logger.write_to_log(log_file_path, log_msg)
        # create paths
        try:
            current_path = os.path.dirname(os.path.realpath(__file__))
            bulk_path = os.path.join(
                DATA_DIR, "courses", semester, course, "uploads/bulk_pdf", gradeable_id, timestamp
            )
            split_path = os.path.join(
                DATA_DIR, "courses", semester, course, "uploads/split_pdf", gradeable_id, timestamp
            )
        except Exception:
            msg = "Process " + str(pid) + ": Failed while parsing args and creating paths"
            print(msg)
            traceback.print_exc()
            logger.write_to_log(log_file_path, msg + "\n" + traceback.format_exc())

        # copy file over to correct folders
        try:
            if not os.path.exists(split_path):
                # if the directory has been made by another job continue as normal
                try:
                    os.makedirs(split_path)
                except Exception:
                    pass

            # copy over file to new directory
            if not os.path.isfile(os.path.join(split_path, filename)):
                shutil.copyfile(
                    os.path.join(bulk_path, filename), os.path.join(split_path, filename)
                )

            # reset permissions just in case, group needs read/write
            # access so submitty_php can view & delete pdfs when they are
            # assigned to a student and/or deleted
            self.add_permissions_recursive(
                split_path,
                stat.S_IRUSR
                | stat.S_IWUSR
                | stat.S_IXUSR
                | stat.S_IRGRP
                | stat.S_IWGRP
                | stat.S_IXGRP
                | stat.S_ISGID,  # noqa: E222
                stat.S_IRUSR
                | stat.S_IWUSR
                | stat.S_IXUSR
                | stat.S_IRGRP
                | stat.S_IWGRP
                | stat.S_IXGRP
                | stat.S_ISGID,  # noqa: E222
                stat.S_IRUSR | stat.S_IWUSR | stat.S_IRGRP | stat.S_IWGRP,
            )  # noqa: E222

            # move to copy folder
            os.chdir(split_path)
        except Exception:
            msg = "Process " + str(pid) + ": Failed while copying files"
            print(msg)
            traceback.print_exc()
            logger.write_to_log(log_file_path, msg + "\n" + traceback.format_exc())
            return

        try:
            if is_qr:
                bulk_qr_split.main(
                    [filename, split_path, qr_prefix, qr_suffix, log_file_path, use_ocr]
                )
            else:
                bulk_upload_split.main([filename, split_path, num, log_file_path])
        except Exception:
            msg = "Failed to launch bulk_split subprocess!"
            print(msg)
            traceback.print_exc()
            logger.write_to_log(log_file_path, msg + "\n" + traceback.format_exc())
            return

        os.chdir(split_path)
        # if the original file has been deleted, continue as normal
        try:
            os.remove(filename)
        except Exception:
            pass

        os.chdir(current_path)


class GeneratePdfImages(AbstractJob):
    def run_job(self):
        pdf_file_path = self.job_details["pdf_file_path"]
        output_dir = self.job_details["output_dir"]
        # optionally get redactions
        redactions = self.job_details.get("redactions", [])
        generate_pdf_images.main(
            pdf_file_path,
            output_dir,
            [generate_pdf_images.Redaction(**r) for r in redactions],
        )

    def cleanup_job(self):
        pass


# pylint: disable=abstract-method
class CreateCourse(AbstractJob):
    def validate_job_details(self):
        if not self._validate_course_repo_details():
            return False
        for key in ["semester", "course", "head_instructor", "group_name"]:
            if key not in self.job_details or self.job_details[key] is None:
                return False
            if self.job_details[key] in ["", ".", ".."]:
                return False
            if self.job_details[key] != os.path.basename(self.job_details[key]):
                return False
        # the term and course are part of the course's paths and database name
        for key in ["semester", "course"]:
            if not re.fullmatch(r"[a-z0-9_]+", self.job_details[key]):
                return False
        return True

    def run_job(self):
        semester = self.job_details["semester"]
        course = self.job_details["course"]
        head_instructor = self.job_details["head_instructor"]
        base_group = self.job_details["group_name"]
        repo_url = self.job_details.get("course_repo_url", "")
        repo_branch = self.job_details.get("course_repo_branch", "main")
        repo_subdirectory = self.job_details.get("course_repo_subdirectory", "")

        log_file_path = Path(
            DATA_DIR,
            "logs",
            "course_creation",
            "{}_{}_{}_{}.txt".format(semester, course, head_instructor, base_group),
        )

        with log_file_path.open("w") as output_file:
            create_result = subprocess.run(
                [
                    "sudo",
                    "/usr/local/submitty/sbin/create_course.sh",
                    semester,
                    course,
                    head_instructor,
                    base_group,
                ],
                stdout=output_file,
                stderr=output_file,
            )
            course_created = create_result.returncode == 0
            subprocess.run(
                [
                    "sudo",
                    "/usr/local/submitty/sbin/adduser_course.py",
                    head_instructor,
                    semester,
                    course,
                ],
                stdout=output_file,
                stderr=output_file,
            )
            if VERIFIED_ADMIN_USER != "":
                subprocess.run(
                    [
                        "sudo",
                        "/usr/local/submitty/sbin/adduser_course.py",
                        VERIFIED_ADMIN_USER,
                        semester,
                        course,
                    ],
                    stdout=output_file,
                    stderr=output_file,
                )

            if repo_url != "" and not course_created:
                # create_course.sh writes config/config.json before it touches
                # the database, and it deletes the master courses row when the
                # initial migration fails. The leftover file is therefore not
                # proof that the course exists. Without this check a refused
                # creation would rewrite an existing course's repository
                # settings and queue a pull against it.
                print(
                    "Skipping initial course repository sync: course creation reported "
                    f"failure (exit status {create_result.returncode}).",
                    file=output_file,
                )
            elif repo_url != "":
                course_config_path = os.path.join(
                    DATA_DIR, "courses", semester, course, "config", "config.json"
                )
                try:
                    course_json = SyncCourseRepo._safe_read_json(course_config_path)
                    course_details = course_json.get("course_details", {})
                    if isinstance(course_details, dict):
                        course_details["course_repo_url"] = repo_url
                        course_details["course_repo_branch"] = repo_branch
                        course_details["course_repo_subdirectory"] = repo_subdirectory
                        SyncCourseRepo._write_json_atomic(course_config_path, course_json)

                        sync_job_path = os.path.join(
                            DATA_DIR,
                            "daemon_job_queue",
                            f"sync_course_repo__{semester}__{course}.json",
                        )
                        if not os.path.isfile(sync_job_path):
                            sync_job = {
                                "job": "SyncCourseRepo",
                                "semester": semester,
                                "course": course,
                                "triggered_by": self.job_details.get("triggered_by", ""),
                            }
                            SyncCourseRepo._write_json_atomic(sync_job_path, sync_job)
                    else:
                        print(
                            "Skipping initial course repository sync: config.json course_details is invalid.",
                            file=output_file,
                        )
                except Exception as exc:
                    print(
                        f"Failed to configure initial course repository sync: {exc}",
                        file=output_file,
                    )

    def _validate_course_repo_details(self):
        """Check the repository fields a course may be created with.

        Creation accepts the same repository settings the course settings page
        does, so they have to pass the same checks before the course exists.
        """
        repo_url = str(self.job_details.get("course_repo_url", "")).strip()
        repo_branch = str(self.job_details.get("course_repo_branch", "main")).strip() or "main"
        repo_subdirectory = (
            str(self.job_details.get("course_repo_subdirectory", "")).strip().strip("/")
        )

        if not SyncCourseRepo._validate_repo_url(repo_url, allow_empty=True):
            return False
        if not SyncCourseRepo._validate_branch(repo_branch):
            return False
        if not SyncCourseRepo._validate_subdirectory(repo_subdirectory):
            return False

        self.job_details["course_repo_url"] = repo_url
        self.job_details["course_repo_branch"] = repo_branch
        self.job_details["course_repo_subdirectory"] = repo_subdirectory
        return True

    def cleanup_job(self):
        pass


class UpdateDockerImages(AbstractJob):
    def run_job(self):
        today = datetime.datetime.now()
        log_path = os.path.join(DATA_DIR, "logs", "docker")
        log_file_path = os.path.join(
            log_path, "{:04d}{:02d}{:02d}.txt".format(today.year, today.month, today.day)
        )
        flag = os.O_EXCL | os.O_WRONLY
        if not os.path.exists(log_file_path):
            flag = flag | os.O_CREAT
        log_fd = os.open(log_file_path, flag)
        script_path = os.path.join(
            INSTALL_DIR, "sbin", "shipper_utils", "update_and_install_workers.py"
        )
        with os.fdopen(log_fd, "a") as output_file:
            subprocess.run(
                [VENV_PATH, script_path, "--docker_images"], stdout=output_file, stderr=output_file
            )

        log_msg = "[Last ran on: {:04d}-{:02d}-{:02d} {:02d}:{:02d}:{:02d}]\n".format(
            today.year, today.month, today.day, today.hour, today.minute, today.second
        )
        logger.write_to_log(log_file_path, log_msg)

    def cleanup_job(self):
        pass


class UpdateSystemInfo(AbstractJob):
    def run_job(self):
        today = datetime.datetime.now()
        log_folder = os.path.join(DATA_DIR, "logs", "sysinfo")
        log_file = os.path.join(log_folder, f"{today.strftime('%Y%m%d')}.txt")

        flag = os.O_EXCL | os.O_WRONLY
        if not os.path.exists(log_file):
            flag = flag | os.O_CREAT
        log = os.open(log_file, flag)

        script = os.path.join(INSTALL_DIR, "sbin", "shipper_utils", "get_sysinfo.py")
        with os.fdopen(log, "a") as output_file:
            subprocess.run(
                [VENV_PATH, script, "--workers", "service", "disk", "sysload"],
                stdout=output_file,
                stderr=output_file,
            )

        log_msg = f"[Last ran on: {today.isoformat()}]\n"
        logger.write_to_log(log_file, log_msg)

    def cleanup_job(self):
        pass


# Used to regenerate images for all submissions in a bulk upload
class RegenerateBulkImages(AbstractJob):
    def run_job(self):
        folder = self.job_details["pdf_file_path"]
        redactions = [
            generate_pdf_images.Redaction(**r) for r in self.job_details.get("redactions", [])
        ]
        # Support configurable parallel workers (default to None for auto-detection)
        max_workers = self.job_details.get("max_workers", None)
        regenerate_bulk_images.main(folder, redactions, max_workers)

    def cleanup_job(self):
        pass


class DocxToPDF(AbstractJob):
    def run_job(self):
        log_dir = os.path.join(DATA_DIR, "logs", "docx_to_pdf")
        today = datetime.datetime.now()
        log_file = os.path.join(
            log_dir, "{:04d}{:02d}{:02d}.txt".format(today.year, today.month, today.day)
        )
        log = open(log_file, "a")
        log.write("\n")

        try:
            term = self.job_details["term"]
            course = self.job_details["course"]
            gradeable = self.job_details["gradeable"]
            user = self.job_details["user"]
            version = self.job_details["version"]

            course_dir = os.path.join(DATA_DIR, "courses", term, course)
            submissions_dir = os.path.join(course_dir, "submissions")
            submissions_processed_dir = os.path.join(course_dir, "submissions_processed")

            submissions_path = os.path.join(submissions_dir, gradeable, user, str(version))
            submissions_processed_path = os.path.join(
                submissions_processed_dir, gradeable, user, str(version), "convert_docx_to_pdf"
            )

            if not os.path.isdir(submissions_processed_path):
                os.makedirs(submissions_processed_path)

            docx_MIME_TYPES = [
                "application/vnd.openxmlformats-officedocument.wordprocessingml.document"
            ]

            docx_files = []

            for root, _, files in os.walk(submissions_path):
                for file in files:
                    file_path = os.path.join(root, file)
                    mimetype, _ = mimetypes.guess_type(file_path)
                    if mimetype in docx_MIME_TYPES:
                        docx_files.append(file_path)

            with TemporaryDirectory() as tmpdir:
                os.mkdir(os.path.join(tmpdir, "docx_files"))

                for i in range(len(docx_files)):
                    numfolder = os.path.join(tmpdir, "docx_files", str(i))
                    os.mkdir(numfolder)
                    shutil.copyfile(
                        docx_files[i], os.path.join(numfolder, os.path.basename(docx_files[i]))
                    )

                client = docker.from_env(timeout=60)
                container = client.containers.run(
                    image="submitty/libreoffice-writer:latest",
                    command=[
                        "/bin/bash",
                        "-c",
                        f'for x in /app/docx_files/*/; \
                            do libreoffice --headless --convert-to pdf --outdir "$x"out "$x"*; done; \
                            chown -R {os.getuid()}:{os.getgid()} /app/docx_files',
                    ],
                    volumes={tmpdir: {"bind": "/app", "mode": "rw"}},
                    stdout=True,
                    stderr=True,
                    detach=True,
                )

                try:
                    container.wait(timeout=8)
                except requests.exceptions.ConnectionError:
                    log.write("Container timed out...\n")

                log.write(
                    "Output from libreoffice container:\n----------------------------------\n"
                    + container.logs().decode("utf-8")
                )
                container.stop()
                container.remove()

                stat_parent = os.stat(submissions_processed_path)
                for i in range(len(docx_files)):
                    dest = os.path.join(
                        submissions_processed_path,
                        os.path.relpath(docx_files[i], submissions_path) + ".pdf",
                    )
                    os.makedirs(os.path.dirname(dest), 0o2755, exist_ok=True)
                    out_dir = os.path.join(tmpdir, "docx_files", str(i), "out")
                    if not os.path.isdir(out_dir):
                        log.write(f"Failed to generate output for '{docx_files[i]}'\n")
                        continue
                    out_contents = os.listdir(out_dir)
                    if len(out_contents) != 1:
                        log.write(f"Failed to generate output for '{docx_files[i]}'\n")
                        continue
                    src = os.path.join(out_dir, out_contents[0])
                    os.rename(src, dest)
                    os.chown(dest, stat_parent.st_uid, stat_parent.st_gid)
                    os.chmod(dest, 0o644)
        except Exception as e:
            log.write(f"ERROR: {e}\n")
        finally:
            log.close()
            log_msg = f"[Last ran on: {today.isoformat()}]\n"
            logger.write_to_log(log_file, log_msg)


class GradingClustering(CourseGradeableJob):
    required_keys = CourseGradeableJob.required_keys + ["algorithm"]

    def run_job(self):
        semester = self.job_details["semester"]
        course = self.job_details["course"]
        gradeable = self.job_details["gradeable"]
        algorithm = self.job_details["algorithm"]

        script = str(Path(INSTALL_DIR, "sbin", "grading_clustering", "main.py"))
        subprocess.run([VENV_PATH, script, semester, course, gradeable, algorithm], check=True)
