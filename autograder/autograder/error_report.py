"""Persist autograding failure reasons where the site can read them.

When grading fails (worker crash, no compatible worker, shipper exception) the
only durable artifact today is a daemon log line; the student-facing UI just
reports a generic error.  This module writes a small, versioned JSON file into
the version's results directory:

    courses/{term}/{course}/results/{gradeable}/{who}/{version}/autograding_error.json

Contract (schema_version 1):

    {
        "schema_version": 1,
        "source": "worker" | "scheduler" | "shipper",
        "error_type": "<machine-readable failure class>",
        "message": "<=300 chars, single line, safe to show students>",
        "detail": "<=500 chars, single line, shown to graders only>",
        "timestamp": "Submitty date string",
        "job_id": "optional, correlates with daemon logs"
    }

Design notes:

- Writes are best-effort and idempotent: any failure is logged and returns
  False, never raises — surfacing an error must not break grading itself.
- Files are written atomically (temp file + os.replace) and chmod'ed 0644 so
  the site (submitty_php, member of ta_www_group) can read them regardless of
  the daemon's umask.
- A later successful regrade removes the whole results directory, clearing any
  stale error file with it.
- generate_output jobs are skipped: they have no per-version student UI.
"""

import contextlib
import json
import os
from typing import Optional

from submitty_utils import dateutils

from .config import Config

ERROR_FILE_NAME = "autograding_error.json"
SCHEMA_VERSION = 1
MAX_MESSAGE_CHARS = 300
MAX_DETAIL_CHARS = 500

# Student-safe failure summaries: single source of truth for the wording shown
# in the results UI.  Never embed tracebacks or filesystem paths in these.
MSG_WORKER_CRASH = (
    "The autograder crashed while processing this submission. Please contact your instructor."
)
MSG_FETCH_FAILURE = (
    "Grading results could not be retrieved from the worker machine. "
    "Please contact your instructor."
)
MSG_BAD_STATUS = (
    "The grading worker returned an unexpected status for this submission. "
    "Please contact your instructor."
)
MSG_UNPACK_FAILURE = "Grading results could not be processed. Please contact your instructor."
MSG_GRADING_EXCEPTION = (
    "An unexpected error occurred while autograding this submission. "
    "Please contact your instructor."
)
MSG_SUBMISSION_MISSING = (
    "The submission files for this job could not be found. Please contact your instructor."
)


def msg_no_compatible_worker(capability: str) -> str:
    """Build the student-safe message for a job no worker can run."""
    return (
        f"No grading worker with the required capability '{capability}' is available "
        "for this submission. Please contact your instructor."
    )


def _single_line(value, limit: int) -> str:
    """Collapse whitespace/newlines and bound the length of a payload field."""
    collapsed = " ".join(str(value).split())
    if len(collapsed) > limit:
        return collapsed[: limit - 3] + "..."
    return collapsed


def summarize_traceback(text) -> str:
    """Reduce a possibly multi-line traceback/message to its final line.

    The last non-empty line of a Python traceback is the exception itself
    (e.g. ``ValueError: boom``) — the part worth keeping in the grader-only
    ``detail`` field once :func:`_single_line` has bounded it.  Plain
    single-line text passes through unchanged; ``None``/blank input yields "".
    """
    if text is None:
        return ""
    lines = [line.strip() for line in str(text).splitlines() if line.strip()]
    return lines[-1] if lines else ""


def _is_safe_component(value) -> bool:
    """Return True when value can be used as a single path component."""
    if value is None or isinstance(value, (dict, list, bool)):
        return False
    text = str(value)
    if not text.strip():
        return False
    return (
        text not in (".", "..")
        and "/" not in text
        and "\\" not in text
        and "\x00" not in text
        and os.sep not in text
    )


def _log_error(config: Config, message: str, job_id: Optional[str]) -> None:
    """Report a write problem without ever letting logging itself raise."""
    try:
        config.logger.log_message(message, job_id=job_id)
    except Exception:
        # Last resort so a failure to report a failure is never silent.
        print(message)


def compute_results_path(config: Config, queue_obj) -> Optional[str]:
    """Build the version results directory for queue_obj.

    Returns None when the queue object is malformed or the job is not a
    per-version submission (generate_output), i.e. when no student-facing
    results directory exists to hold an error file.
    """
    if not isinstance(queue_obj, dict):
        return None
    if queue_obj.get("generate_output", False):
        return None
    term = queue_obj.get("term") or queue_obj.get("semester")
    required = ("course", "gradeable", "who", "version")
    if term is None or any(key not in queue_obj for key in required):
        return None
    components = (term,) + tuple(queue_obj[key] for key in required)
    if not all(_is_safe_component(value) for value in components):
        return None
    course, gradeable, who, version = (str(queue_obj[key]) for key in required)
    return os.path.join(
        str(config.submitty["submitty_data_dir"]),
        "courses",
        str(term),
        course,
        "results",
        gradeable,
        who,
        version,
    )


def write_autograding_error(
    config: Config,
    queue_obj,
    *,
    source: str,
    error_type: str,
    message: str,
    detail: str = "",
    job_id: Optional[str] = None,
) -> bool:
    """Atomically write autograding_error.json for the job's version.

    Best-effort: returns True only when the file is on disk, False (with a
    logged ERROR) for malformed input or an unwritable location, and never
    raises.  Safe to call repeatedly for the same job.
    """
    for name, value in (("source", source), ("error_type", error_type), ("message", message)):
        if not isinstance(value, str) or not value.strip():
            _log_error(config, f"ERROR: {ERROR_FILE_NAME} write skipped: blank {name}", job_id)
            return False
    if not isinstance(queue_obj, dict):
        _log_error(
            config, f"ERROR: {ERROR_FILE_NAME} write skipped: malformed queue object", job_id
        )
        return False
    if queue_obj.get("generate_output", False):
        # Not applicable: generated output has no per-version student UI.
        return False
    results_path = compute_results_path(config, queue_obj)
    if results_path is None:
        _log_error(
            config,
            f"ERROR: {ERROR_FILE_NAME} write skipped: queue object is missing "
            "term/course/gradeable/who/version",
            job_id,
        )
        return False

    payload = {
        "schema_version": SCHEMA_VERSION,
        "source": _single_line(source, MAX_MESSAGE_CHARS),
        "error_type": _single_line(error_type, MAX_MESSAGE_CHARS),
        "message": _single_line(message, MAX_MESSAGE_CHARS),
        "detail": _single_line("" if detail is None else detail, MAX_DETAIL_CHARS),
        "timestamp": dateutils.write_submitty_date(milliseconds=True),
    }
    if job_id is not None:
        payload["job_id"] = str(job_id)

    final_path = os.path.join(results_path, ERROR_FILE_NAME)
    tmp_path = f"{final_path}.{os.getpid()}.tmp"
    try:
        os.makedirs(results_path, exist_ok=True)
        with open(tmp_path, "w", encoding="utf-8") as outfile:
            json.dump(payload, outfile, indent=4, sort_keys=True)
        os.chmod(tmp_path, 0o644)
        os.replace(tmp_path, final_path)
    except Exception as e:
        with contextlib.suppress(OSError):
            os.remove(tmp_path)
        _log_error(
            config, f"ERROR: failed to write {ERROR_FILE_NAME} to {results_path}: {e}", job_id
        )
        return False
    return True
