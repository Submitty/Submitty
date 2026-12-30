"""
Writes out submission datetime details (when it was submitted, how long it was in grading
process, etc) to a history.json file which is a list of all grading attempts for a
particular submission (including initial grading of it and all regrades).
"""

import os
import collections
import json
from datetime import datetime
from submitty_utils import dateutils
import fcntl
import traceback
import zipfile
import stat
import subprocess
import shutil
import codecs
import glob
import docker

from typing import Optional


class Logger:
    """Specialized logger class that accumulates stack traces."""

    def __init__(
        self,
        *,
        log_dir: str,
        stack_trace_dir: str,
        capture_traces: bool = False,
        # This used to be "UNKNOWN", but "NO JOB" better describes the circumstances.
        job_id: str = "NO JOB",
    ):
        self.log_dir = log_dir
        self.stack_trace_dir = stack_trace_dir
        self.capture_traces = capture_traces
        self.accumulated_traces = []
        self.job_id = job_id

    def _log_filename(self) -> str:
        """Get the name of the file that should be logged into.

        Currently, this is in the format YYYYMMDD.txt.
        """
        now = dateutils.get_current_time()
        return f"{datetime.strftime(now, '%Y%m%d')}.txt"

    @property
    def log_path(self) -> str:
        """Get the full path to the regular logging file."""
        return os.path.join(self.log_dir, self._log_filename())

    @property
    def stack_trace_path(self) -> str:
        """Get the full path to the stack trace logging file."""
        return os.path.join(self.stack_trace_dir, self._log_filename())

    def log_message(
        self,
        message: str,
        *,
        is_batch: bool = False,
        which_untrusted: str = "",
        jobname: str = "",
        timelabel: str = "",
        elapsed_time: Optional[int] = None,
        job_id: Optional[str] = None,
    ):
        """Log a message to this logger's configured log directory."""
        now = dateutils.get_current_time()
        easy_to_read_date = dateutils.write_submitty_date(now, True)
        batch_string = "BATCH" if is_batch else ""
        if elapsed_time is None:
            elapsed_time = -1
        elapsed_time_string = "" if elapsed_time < 0 else "{:9.3f}".format(elapsed_time)
        time_unit = "" if elapsed_time < 0 else "sec"
        job_id = job_id or self.job_id
        parts = (
            easy_to_read_date,
            f"{job_id:>6s}",
            f"{batch_string:>5s}",
            f"{which_untrusted:>11s}",
            f"{jobname:75s}",
            f"{timelabel:6s} {elapsed_time_string:>9s} {time_unit:>3s}",
            message,
        )
        write_to_log(self.log_path, " | ".join((str(x) for x in parts)))

    def log_stack_trace(
        self,
        trace: str,
        *,
        is_batch: bool = False,
        which_untrusted: str = "",
        job_id: Optional[str] = None,
        jobname: str = "",
        echo_source: Optional[str] = None,
    ):
        """Log a stack trace to this logger's configured stack trace directory."""
        job_id = job_id or self.job_id
        # Save the parameters to this trace so we can duplicate these on the
        # shipper's end once the job finishes.
        #
        # TODO: Maybe we want to store time info too? Might need to think a bit
        #       more in terms of the stack traces log file format.
        if self.capture_traces:
            self.accumulated_traces.append(
                {
                    "trace": trace,
                    "is_batch": is_batch,
                    "which_untrusted": which_untrusted,
                    "job_id": job_id,
                    "jobname": jobname,
                }
            )
        # Always run this since this could be deleted without us knowing
        os.makedirs(self.stack_trace_dir, exist_ok=True)

        now = dateutils.get_current_time()
        easy_to_read_date = dateutils.write_submitty_date(now, True)

        message = f"[{easy_to_read_date}][{job_id:>6s}]\n"
        if echo_source is not None:
            message += f"== (Echoed from {echo_source})\n"
        message += f"== Batch? {is_batch}\n"
        message += f"== Which: {which_untrusted}\n"
        message += f"==   Job: {jobname}\n"
        for line in trace.splitlines():
            message += f"== {line}\n"
        message = message.strip()
        write_to_log(self.stack_trace_path, message)


def just_write_grade_history(
    json_file,
    assignment_deadline,
    submission_time,
    seconds_late,
    first_access_time,
    access_duration,
    queue_time,
    batch_regrade,
    grading_began,
    wait_time,
    grading_finished,
    grade_time,
    autograde_total,
    revision,
    regrade_by,
):

    #####################################
    # LOAD THE PREVIOUS HISTORY
    if os.path.isfile(json_file):
        with open(json_file, "r") as infile:
            obj = json.load(infile, object_pairs_hook=collections.OrderedDict)
    else:
        obj = []

    #####################################
    # CREATE THE NEWEST INFO BLOB
    blob = collections.OrderedDict()
    blob["assignment_deadline"] = assignment_deadline
    blob["submission_time"] = submission_time
    seconds_late = seconds_late
    if seconds_late > 0:
        minutes_late = int((seconds_late + 60 - 1) / 60)
        hours_late = int((seconds_late + 60 * 60 - 1) / (60 * 60))
        days_late = int((seconds_late + 60 * 60 * 24 - 1) / (60 * 60 * 24))
        blob["days_late_before_extensions"] = days_late
    blob["queue_time"] = queue_time
    blob["batch_regrade"] = True if batch_regrade == "BATCH" else False
    blob["first_access_time"] = first_access_time
    blob["access_duration"] = access_duration
    blob["grading_began"] = grading_began
    blob["wait_time"] = wait_time
    blob["grading_finished"] = grading_finished
    blob["grade_time"] = grade_time
    blob["autograde_result"] = autograde_total
    autograde_array = str.split(autograde_total)
    if len(autograde_array) > 0 and autograde_array[0] == "Automatic":
        blob["autograde_total"] = int(autograde_array[3])
        if len(autograde_array) == 6:
            blob["autograde_max_possible"] = int(autograde_array[5])
    if revision:
        blob["revision"] = revision
    if regrade_by:
        blob["regrade_by"] = regrade_by

    #####################################
    #  ADD IT TO THE HISTORY
    obj.append(blob)
    with open(json_file, "w") as outfile:
        json.dump(obj, outfile, indent=4, separators=(",", ": "))


# ==================================================================================
#
#  LOGGING FUNCTIONS
#
# ==================================================================================

CONTAINER_NAME_WIDTH = 30
CONTAINER_ID_WIDTH = 10
EVENT_MESSAGE_WIDTH = 30
EVENT_DURATION_WIDTH = 10


def log_container(log_path, event="", name="", container="", time=0.0):
    """Given a log file, create or append container details."""

    now = dateutils.get_current_time()
    timestamp = dateutils.write_submitty_date(now, True)
    c_name = f"{name:<{CONTAINER_NAME_WIDTH}}"
    c_id = f"{container:<{CONTAINER_ID_WIDTH}}"
    event_msg = f"{event:<{EVENT_MESSAGE_WIDTH}}"
    time_str = f"{f'{time:.3f}sec':>{EVENT_DURATION_WIDTH}}"
    write_to_log(log_path, " | ".join((timestamp, c_name, c_id, event_msg, time_str)))


def write_to_log(log_path, message):
    """Given a log file, create or append message to log file"""
    with open(log_path, "a+") as log_file:
        try:
            fcntl.flock(log_file, fcntl.LOCK_EX | fcntl.LOCK_NB)
            print(message, file=log_file)
            fcntl.flock(log_file, fcntl.LOCK_UN)
        except Exception as e:
            print("Could not gain a lock on the log file.")


# ==================================================================================
#
#  VALIDATION FUNCTIONS
#
# ==================================================================================


def setup_for_validation(config, working_directory, complete_config, is_vcs, testcases, job_id):
    """Prepare a directory for validation by copying in and permissioning the required files."""

    tmp_submission = os.path.join(working_directory, "TMP_SUBMISSION")
    tmp_work = os.path.join(working_directory, "TMP_WORK")
    tmp_results = os.path.join(working_directory, "TMP_RESULTS")
    submission_path = os.path.join(tmp_submission, "submission")
    checkout_subdirectory = complete_config["autograding"].get("use_checkout_subdirectory", "")
    tmp_logs = os.path.join(working_directory, "TMP_SUBMISSION", "tmp_logs")
    tmp_work_test_output = os.path.join(tmp_work, "test_output")
    tmp_work_generated_output = os.path.join(tmp_work, "generated_output")
    tmp_work_instructor_solution = os.path.join(tmp_work, "instructor_solution")
    tmp_autograding = os.path.join(working_directory, "TMP_AUTOGRADING")

    os.mkdir(tmp_work_test_output)
    os.mkdir(tmp_work_generated_output)
    os.mkdir(tmp_work_instructor_solution)

    patterns = complete_config["autograding"]

    # Add all permissions to tmp_work
    add_permissions_recursive(
        tmp_work,
        stat.S_IRUSR
        | stat.S_IWUSR
        | stat.S_IXUSR
        | stat.S_IRGRP
        | stat.S_IWGRP
        | stat.S_IXGRP
        | stat.S_IROTH
        | stat.S_IWOTH
        | stat.S_IXOTH,
        stat.S_IRUSR
        | stat.S_IWUSR
        | stat.S_IXUSR
        | stat.S_IRGRP
        | stat.S_IWGRP
        | stat.S_IXGRP
        | stat.S_IROTH
        | stat.S_IWOTH
        | stat.S_IXOTH,
        stat.S_IRUSR
        | stat.S_IWUSR
        | stat.S_IXUSR
        | stat.S_IRGRP
        | stat.S_IWGRP
        | stat.S_IXGRP
        | stat.S_IROTH
        | stat.S_IWOTH
        | stat.S_IXOTH,
    )

    # Copy required submission/checkout files
    pattern_copy(
        "submission_to_validation",
        patterns["submission_to_validation"],
        submission_path,
        tmp_work,
        tmp_logs,
    )
    checkout_subdir_path = os.path.join(tmp_submission, "checkout", checkout_subdirectory)
    if os.path.exists(checkout_subdir_path):
        pattern_copy(
            "checkout_to_validation",
            patterns["submission_to_validation"],
            checkout_subdir_path,
            tmp_work,
            tmp_logs,
        )

    for c in testcases:
        if c.type == "Compilation":
            pattern_copy(
                "compilation_to_validation",
                patterns["compilation_to_validation"],
                c.secure_environment.directory,
                tmp_work,
                tmp_logs,
            )

    # Copy expected files into the tmp_work_test_output path
    test_output_path = os.path.join(tmp_autograding, "test_output")
    copy_contents_into(config, job_id, test_output_path, tmp_work_test_output, tmp_logs)
    generated_output_path = os.path.join(tmp_autograding, "generated_output")
    copy_contents_into(config, job_id, generated_output_path, tmp_work_generated_output, tmp_logs)

    # Copy in instructor solution code.
    instructor_solution = os.path.join(tmp_autograding, "instructor_solution")
    copy_contents_into(config, job_id, instructor_solution, tmp_work_instructor_solution, tmp_logs)

    # Copy any instructor custom validation code into the tmp work directory
    custom_validation_code_path = os.path.join(tmp_autograding, "custom_validation_code")
    copy_contents_into(config, job_id, custom_validation_code_path, tmp_work, tmp_logs)

    # Copy the .submit.notebook to tmp_work for validation
    submit_notebook_path = os.path.join(tmp_submission, "submission", ".submit.notebook")
    if os.path.exists(submit_notebook_path):
        shutil.copy(submit_notebook_path, os.path.join(tmp_work, ".submit.notebook"))

    # Copy the validation script into this directory.
    bin_runner = os.path.join(tmp_autograding, "bin", "validate.out")
    my_runner = os.path.join(tmp_work, "my_validator.out")

    shutil.copy(bin_runner, my_runner)

    add_permissions_recursive(
        tmp_work,
        stat.S_IROTH | stat.S_IWOTH | stat.S_IXOTH,
        stat.S_IROTH | stat.S_IWOTH | stat.S_IXOTH,
        stat.S_IROTH | stat.S_IWOTH | stat.S_IXOTH,
    )
    add_permissions(
        my_runner, stat.S_IXUSR | stat.S_IXGRP | stat.S_IROTH | stat.S_IWOTH | stat.S_IXOTH
    )


# ==================================================================================
#
#  ARCHIVAL AND PERMISSIONS FUNCTIONS
#
# ==================================================================================


def add_all_permissions(path):
    """Recursively chmod a directory or file 777."""
    if os.path.isdir(path):
        add_permissions_recursive(
            path,
            stat.S_IRUSR
            | stat.S_IWUSR
            | stat.S_IXUSR
            | stat.S_IRGRP
            | stat.S_IWGRP
            | stat.S_IXGRP
            | stat.S_IROTH
            | stat.S_IWOTH
            | stat.S_IXOTH,
            stat.S_IRUSR
            | stat.S_IWUSR
            | stat.S_IXUSR
            | stat.S_IRGRP
            | stat.S_IWGRP
            | stat.S_IXGRP
            | stat.S_IROTH
            | stat.S_IWOTH
            | stat.S_IXOTH,
            stat.S_IRUSR
            | stat.S_IWUSR
            | stat.S_IXUSR
            | stat.S_IRGRP
            | stat.S_IWGRP
            | stat.S_IXGRP
            | stat.S_IROTH
            | stat.S_IWOTH
            | stat.S_IXOTH,
        )
    elif os.path.isfile(path):
        add_permissions(
            path,
            stat.S_IRUSR
            | stat.S_IWUSR
            | stat.S_IXUSR
            | stat.S_IRGRP
            | stat.S_IWGRP
            | stat.S_IXGRP
            | stat.S_IROTH
            | stat.S_IWOTH
            | stat.S_IXOTH,
        )


def lock_down_folder_permissions(top_dir):
    # Chmod a directory to take away group and other rwx.
    os.chmod(
        top_dir,
        os.stat(top_dir).st_mode
        & ~stat.S_IRGRP
        & ~stat.S_IWGRP
        & ~stat.S_IXGRP
        & ~stat.S_IROTH
        & ~stat.S_IWOTH
        & ~stat.S_IXOTH,
    )


def cleanup_stale_containers(user_id_of_runner, my_log_function):
    # Remove any docker containers left over from past runs.
    client = docker.from_env(timeout=60)
    try:
        # Get all containers (running or not) with user_id_of_runner in their name
        # sparse=True gets containers without fully evaluating them. This is important,
        # as race conditions with other grading threads can cause this call to fail otherwise.
        old_containers = client.containers.list(
            all=True, filters={"name": user_id_of_runner}, sparse=True
        )
        for old_container in old_containers:
            try:
                my_log_function(f"Removing stale container {old_container.name}")
                old_container.remove(force=True)
            except docker.errors.NotFound:
                # This is an expected case which does not constitute an error, caused
                # by the use of sparse=True
                pass
            except Exception:
                my_log_function("ERROR: Could not remove docker container")

        # Get all networks with user_id_of_runner in their name
        old_networks = client.networks.list(filters={"name": user_id_of_runner})
        for old_network in old_networks:
            try:
                my_log_function(f"Removing stale network {old_network.name}")
                old_network.remove()
            except Exception:
                my_log_function("ERROR: Could not remove docker network")
    finally:
        client.close()


def prepare_directory_for_autograding(
    config,
    working_directory,
    user_id_of_runner,
    autograding_zip_file,
    submission_zip_file,
    is_test_environment,
):
    """
    Given a working directory, set up that directory for autograding by creating the required subdirectories
    and configuring permissions.
    """

    # If an old (stale) version of the working directory exists, we need to remove it.
    if os.path.exists(working_directory):
        # Make certain we can remove old instances of the working directory.
        if not is_test_environment:
            # The old job's processes may still be running if it was interrupted.
            with open(os.devnull, "w") as devnull:
                killall(config, user_id_of_runner, devnull)
            untrusted_grant_rwx_access(
                config.submitty["submitty_install_dir"], user_id_of_runner, working_directory
            )
        add_all_permissions(working_directory)
        shutil.rmtree(working_directory, ignore_errors=True)

    # Create the working directory
    os.mkdir(working_directory)

    # Important directory variables.
    tmp_autograding = os.path.join(working_directory, "TMP_AUTOGRADING")
    tmp_submission = os.path.join(working_directory, "TMP_SUBMISSION")
    tmp_work = os.path.join(working_directory, "TMP_WORK")
    tmp_logs = os.path.join(working_directory, "TMP_SUBMISSION", "tmp_logs")
    submission_path = os.path.join(tmp_submission, "submission")
    tmp_work_test_input = os.path.join(tmp_work, "test_input")

    os.mkdir(tmp_work)
    os.mkdir(tmp_work_test_input)

    # Unzip the autograding and submission folders
    unzip_this_file(autograding_zip_file, tmp_autograding)
    unzip_this_file(submission_zip_file, tmp_submission)

    with open(os.path.join(tmp_autograding, "complete_config.json"), "r") as infile:
        complete_config_obj = json.load(infile)

    # Handle the case where a student errantly submits to multiple parts of a one part only gradeable.
    if complete_config_obj.get("one_part_only", False) is True:
        allow_only_one_part(submission_path, log_path=os.path.join(tmp_logs, "overall.txt"))

    with open(os.path.join(tmp_submission, "queue_file.json"), "r") as infile:
        queue_obj = json.load(infile)
    job_id = queue_obj["job_id"]

    # copy output files
    test_input_path = os.path.join(tmp_autograding, "test_input")
    # Copy test input files into tmp_work_test_input.
    copy_contents_into(config, job_id, test_input_path, tmp_work_test_input, tmp_logs)

    # Lock down permissions on the unzipped folders/test input folder to stop untrusted users from gaining access.
    lock_down_folder_permissions(tmp_work_test_input)
    lock_down_folder_permissions(tmp_autograding)
    lock_down_folder_permissions(tmp_submission)


def archive_autograding_results(
    config,
    working_directory: os.PathLike,
    job_id: str,
    which_untrusted: str,
    is_batch_job: bool,
    complete_config_obj: dict,
    gradeable_config_obj: dict,
    queue_obj: dict,
    is_test_environment: bool,
):
    """After grading is finished, archive the results."""

    tmp_autograding = os.path.join(working_directory, "TMP_AUTOGRADING")
    tmp_submission = os.path.join(working_directory, "TMP_SUBMISSION")
    tmp_work = os.path.join(working_directory, "TMP_WORK")
    tmp_logs = os.path.join(working_directory, "TMP_SUBMISSION", "tmp_logs")
    tmp_results = os.path.join(working_directory, "TMP_RESULTS")
    submission_path = os.path.join(tmp_submission, "submission")
    random_output_path = os.path.join(tmp_work, "random_output")

    # REMOVE THIS After a few patches as this ensures backwards compatibility
    term_or_semester = None
    if "term" in queue_obj:
        term_or_semester = "term"
    else:
        config.logger.log_message("Generated config file is using 'semester' instead of 'term'")
        term_or_semester = "semester"

    if "generate_output" not in queue_obj:
        partial_path = os.path.join(
            queue_obj["gradeable"], queue_obj["who"], str(queue_obj["version"])
        )
        item_name = os.path.join(
            queue_obj[term_or_semester], queue_obj["course"], "submissions", partial_path
        )
    elif queue_obj["generate_output"]:
        item_name = os.path.join(
            queue_obj[term_or_semester],
            queue_obj["course"],
            "generated_output",
            queue_obj["gradeable"],
        )
    results_public_dir = os.path.join(tmp_results, "results_public")
    results_details_dir = os.path.join(tmp_results, "details")
    patterns = complete_config_obj["autograding"]

    # Copy work to details
    pattern_copy(
        "work_to_details", patterns["work_to_details"], tmp_work, results_details_dir, tmp_logs
    )

    # Copy work to public
    if "work_to_public" in patterns:
        pattern_copy(
            "work_to_public", patterns["work_to_public"], tmp_work, results_public_dir, tmp_logs
        )

    if os.path.exists(random_output_path):
        pattern_copy(
            "work_to_random_output",
            [
                os.path.join(random_output_path, "**", "*.txt"),
            ],
            tmp_work,
            tmp_results,
            tmp_logs,
        )
    # timestamp of first access to the gradeable page
    first_access_string = ""
    # grab the submission time
    if "generate_output" in queue_obj and queue_obj["generate_output"]:
        submission_string = ""
    else:
        with open(
            os.path.join(tmp_submission, "submission", ".submit.timestamp"), "r"
        ) as submission_time_file:
            submission_string = submission_time_file.read().rstrip()
        # grab the first access to the gradeable page (if it exists)
        user_assignment_access_filename = os.path.join(
            tmp_submission, "submission", ".user_assignment_access.json"
        )
        if os.path.exists(user_assignment_access_filename):
            with open(user_assignment_access_filename, "r") as access_file:
                obj = json.load(access_file)
                # can be empty if the student never clicks on the page and the
                # instructor makes a submission for the student
                if len(obj):
                    first_access_string = obj[0]["timestamp"]

    history_file_tmp = os.path.join(tmp_submission, "history.json")
    history_file = os.path.join(tmp_results, "history.json")
    if os.path.isfile(history_file_tmp) and not is_test_environment:
        shutil.move(history_file_tmp, history_file)
        # fix permissions
        ta_group_id = os.stat(tmp_results).st_gid
        os.chown(history_file, int(config.submitty_users["daemon_uid"]), ta_group_id)
        add_permissions(history_file, stat.S_IRGRP)
    grading_finished = dateutils.get_current_time()
    grade_result = ""
    if "generate_output" not in queue_obj:
        try:
            shutil.copy(os.path.join(tmp_work, "grade.txt"), tmp_results)
            with open(os.path.join(tmp_work, "grade.txt")) as f:
                lines = f.readlines()
                for line in lines:
                    line = line.rstrip("\n")
                    if line.startswith("Automatic grading total:"):
                        grade_result = line
        except Exception as e:
            with open(os.path.join(tmp_logs, "overall.txt"), "a") as f:
                f.write(
                    f"\n\nERROR: Grading incomplete -- Could not process {os.path.join(tmp_work, 'grade.txt')}"
                )
            config.logger.log_message(
                "ERROR: could not process grade.txt. See stack trace entry for more details.",
                job_id=job_id,
                is_batch=is_batch_job,
                which_untrusted=which_untrusted,
                jobname=item_name,
            )
            config.logger.log_stack_trace(
                traceback.format_exc(),
                job_id=job_id,
                is_batch=is_batch_job,
                which_untrusted=which_untrusted,
                jobname=item_name,
            )

        submission_datetime = dateutils.read_submitty_date(submission_string)
        submission_longstring = dateutils.write_submitty_date(submission_datetime)

        # compute lateness (if there is a due date / submission deadline)
        gradeable_deadline_string = gradeable_config_obj["date_due"]
        if gradeable_deadline_string is None:
            print("NO DEADLINE")
            gradeable_deadline_longstring = "None"
            seconds_late = 0
        else:
            print("DEADLINE IS '" + str(gradeable_deadline_string) + "'")
            gradeable_deadline_datetime = dateutils.read_submitty_date(gradeable_deadline_string)
            gradeable_deadline_longstring = dateutils.write_submitty_date(
                gradeable_deadline_datetime
            )
            seconds_late = int((submission_datetime - gradeable_deadline_datetime).total_seconds())

        # compute the access duration in seconds (if it exists)
        access_duration = -1
        if first_access_string != "":
            first_access_datetime = dateutils.read_submitty_date(first_access_string)
            access_duration = int((submission_datetime - first_access_datetime).total_seconds())

        # note: negative = not late
        grading_finished_longstring = dateutils.write_submitty_date(grading_finished)

        with open(os.path.join(tmp_submission, ".grading_began"), "r") as f:
            grading_began_longstring = f.read()
        grading_began = dateutils.read_submitty_date(grading_began_longstring)

        gradingtime = (grading_finished - grading_began).total_seconds()

        queue_obj["gradingtime"] = gradingtime
        queue_obj["grade_result"] = grade_result
        queue_obj["which_untrusted"] = which_untrusted
        waittime = queue_obj["waittime"]

        try:
            # Make certain results.json is utf-8 encoded.
            results_json_path = os.path.join(tmp_work, "results.json")
            with codecs.open(results_json_path, "r", encoding="utf-8", errors="ignore") as infile:
                results_str = "".join(line.rstrip() for line in infile)
                results_obj = json.loads(results_str)
            with open(results_json_path, "w") as outfile:
                json.dump(results_obj, outfile, indent=4)

            shutil.move(results_json_path, os.path.join(tmp_results, "results.json"))
        except Exception as e:
            with open(os.path.join(tmp_logs, "overall.txt"), "a") as f:
                f.write(
                    f"\n\nERROR: Grading incomplete -- Could not open/write {os.path.join(tmp_work, 'results.json')}"
                )
            config.logger.log_message(
                "ERROR: results.json read/write error",
                job_id=job_id,
                is_batch=is_batch_job,
                which_untrusted=which_untrusted,
                jobname=item_name,
            )
            config.logger.log_stack_trace(
                traceback.format_exc(),
                job_id=job_id,
                is_batch=is_batch_job,
                which_untrusted=which_untrusted,
                jobname=item_name,
            )

        # Rescue custom validator files
        custom_validator_output_directory = os.path.join(tmp_results, "custom_validator_output")
        pattern_copy(
            "rescue_custom_validator_validation_jsons",
            [
                os.path.join(tmp_work, "validation_results_*.json"),
            ],
            tmp_work,
            custom_validator_output_directory,
            tmp_logs,
        )
        pattern_copy(
            "rescue_custom_validator_logs",
            [
                os.path.join(tmp_work, "validation_logfile_*.txt"),
            ],
            tmp_work,
            custom_validator_output_directory,
            tmp_logs,
        )
        pattern_copy(
            "rescue_custom_validator_errors",
            [
                os.path.join(tmp_work, "validation_stderr_*.txt"),
            ],
            tmp_work,
            custom_validator_output_directory,
            tmp_logs,
        )

        just_write_grade_history(
            history_file,
            gradeable_deadline_longstring,
            submission_longstring,
            seconds_late,
            first_access_string,
            access_duration,
            queue_obj["queue_time"],
            "BATCH" if is_batch_job else "INTERACTIVE",
            grading_began_longstring,
            int(waittime),
            grading_finished_longstring,
            int(gradingtime),
            grade_result,
            queue_obj.get("revision", None),
            queue_obj.get("regrade_by", None),
        )

        with open(os.path.join(tmp_logs, "overall.txt"), "a") as f:
            f.write("FINISHED GRADING!\n")

        config.logger.log_message(
            grade_result,
            job_id=job_id,
            is_batch=is_batch_job,
            which_untrusted=which_untrusted,
            jobname=item_name,
            timelabel="grade:",
            elapsed_time=gradingtime,
        )

    with open(os.path.join(tmp_results, "queue_file.json"), "w") as outfile:
        json.dump(queue_obj, outfile, sort_keys=True, indent=4, separators=(",", ": "))

    # save the logs!
    shutil.copytree(tmp_logs, os.path.join(tmp_results, "logs"))

    # Save the .submit.notebook
    # Copy the .submit.notebook to tmp_work for validation
    submit_notebook_path = os.path.join(tmp_submission, "submission", ".submit.notebook")
    if os.path.exists(submit_notebook_path):
        shutil.copy(submit_notebook_path, os.path.join(tmp_results, ".submit.notebook"))


def allow_only_one_part(path, log_path=os.devnull):
    """
    Given a path to a directory, iterate through the directory and detect folders that start with
    "part". If there is more than one and they have files, then delete all of the part folders except
    for the first one that has files.

    An example would be if you had the folder structure:
    part1/
        test.py
    part2/
        test.cpp

    Then the part2 folder would be deleted, leaving just the part1 folder.

    :param path: string filepath to directory to scan for parts in
    :param log_path: string filepath to file to write print statements to
    """
    if not os.path.isdir(path):
        return
    with open(log_path, "a") as log:
        clean_directories = []
        print("Clean up multiple parts")
        log.flush()
        for entry in sorted(os.listdir(path)):
            full_path = os.path.join(path, entry)
            if not os.path.isdir(full_path) or not entry.startswith("part"):
                continue
            count = len(os.listdir(full_path))
            print("{}: {}".format(entry, count))
            if count > 0:
                clean_directories.append(full_path)

        if len(clean_directories) > 1:
            print(
                "Student submitted to multiple parts in violation of instructions.\n"
                "Removing files from all but first non empty part."
            )

            for i in range(1, len(clean_directories)):
                print("REMOVE: {}".format(clean_directories[i]))
                for entry in os.listdir(clean_directories[i]):
                    print("  -> {}".format(entry))
                shutil.rmtree(clean_directories[i])


# go through the testcase folder (e.g. test01/) and remove anything
# that matches the test input (avoid archiving copies of these files!)
def remove_test_input_files(overall_log, test_input_path, testcase_folder):
    for path, _subdirs, files in os.walk(test_input_path):
        for name in files:
            relative = path[len(test_input_path) + 1 :]
            my_file = os.path.join(testcase_folder, relative, name)
            if os.path.isfile(my_file):
                print("removing (likely) stale test_input file: ", my_file, file=overall_log)
                overall_log.flush()
                os.remove(my_file)


def add_permissions(item, perms, dir_fd=None):
    """
    Add permissions to a file or directory, if we own it. Symlinks are skipped, because graded
    code can create them and chmod would change the file or directory that they point to.
    """
    # O_PATH and O_NOFOLLOW open the item itself, even if it is a symlink or we can't read it.
    # Checking and changing the opened item means it can't be swapped for another in between.
    fd = os.open(item, os.O_PATH | os.O_NOFOLLOW, dir_fd=dir_fd)
    try:
        item_stat = os.fstat(fd)
        if os.getuid() == item_stat.st_uid and not stat.S_ISLNK(item_stat.st_mode):
            # fchmod doesn't accept O_PATH descriptors, so go through /proc
            os.chmod(f"/proc/self/fd/{fd}", item_stat.st_mode | perms)
        # else, can't change permissions on this file/directory!
    finally:
        os.close(fd)


def add_permissions_recursive(top_dir, root_perms, dir_perms, file_perms):
    # Unlike walk, fwalk gives us an open descriptor for each directory, so a parent directory
    # can't be swapped for a symlink either.
    for _root, dirs, files, root_fd in os.fwalk(top_dir):
        add_permissions(".", root_perms, dir_fd=root_fd)
        for d in dirs:
            add_permissions(d, dir_perms, dir_fd=root_fd)
        for f in files:
            add_permissions(f, file_perms, dir_fd=root_fd)


# copy the files & directories from source to target
# it will create directories as needed
# it's ok if the target directory or subdirectories already exist
# it will overwrite files with the same name if they exist
def copy_contents_into(config, job_id, source, target, tmp_logs):
    if not os.path.isdir(target):
        config.logger.log_message(
            "ERROR: Could not copy contents. The target directory does not exist: " + target,
            job_id=job_id,
        )
        raise RuntimeError("ERROR: the target directory does not exist: '", target, "'")
    if os.path.isdir(source):
        for item in os.listdir(source):
            if os.path.isdir(os.path.join(source, item)):
                if os.path.isdir(os.path.join(target, item)):
                    # recurse
                    copy_contents_into(
                        config,
                        job_id,
                        os.path.join(source, item),
                        os.path.join(target, item),
                        tmp_logs,
                    )
                elif os.path.isfile(os.path.join(target, item)):
                    config.logger.log_message(
                        "ERROR: the target subpath is a file not a directory "
                        f"'{os.path.join(target, item)}'",
                        job_id=job_id,
                    )
                    raise RuntimeError(
                        "ERROR: the target subpath is a file not a directory '",
                        os.path.join(target, item),
                        "'",
                    )
                else:
                    # copy entire subtree
                    shutil.copytree(os.path.join(source, item), os.path.join(target, item))
            else:
                if os.path.exists(os.path.join(target, item)):
                    with open(os.path.join(tmp_logs, "overall.txt"), "a") as f:
                        print(
                            "\nWARNING: REMOVING DESTINATION FILE",
                            os.path.join(target, item),
                            " THEN OVERWRITING: ",
                            os.path.join(source, item),
                            "\n",
                            file=f,
                        )
                    os.remove(os.path.join(target, item))
                try:
                    shutil.copy(os.path.join(source, item), target)
                except Exception as e:
                    config.logger.log_stack_trace(traceback.format_exc(), job_id=job_id)
                    return
    else:
        print(f"{source} is not a directory")


# copy files that match one of the patterns from the source directory
# to the target directory.
def pattern_copy(what, patterns, source, target, tmp_logs):
    with open(os.path.join(tmp_logs, "overall.txt"), "a") as f:
        print(what, " pattern copy ", patterns, " from ", source, " -> ", target, file=f)
        for pattern in patterns:
            for my_file in glob.glob(os.path.join(source, pattern), recursive=True):
                if os.path.islink(my_file):
                    continue
                if os.path.isfile(my_file):
                    # grab the matched name
                    relpath = os.path.relpath(my_file, source)
                    # make the necessary directories leading to the file
                    os.makedirs(os.path.join(target, os.path.dirname(relpath)), exist_ok=True)
                    # copy the file
                    shutil.copy(my_file, os.path.join(target, relpath))
                    print("    COPY ", my_file, " -> ", os.path.join(target, relpath), file=f)
                else:
                    print("skip this directory (will recurse into it later)", my_file, file=f)


def killall(config, which_untrusted, log_file):
    """Killall removes any stray processes belonging to the untrusted user"""
    INSTALL_DIR = config.submitty["submitty_install_dir"]
    VENV_PYTHON = os.path.join(INSTALL_DIR, "venv", "bin", "python3")

    killall_success = subprocess.call(
        [
            os.path.join(INSTALL_DIR, "sbin", "untrusted_execute"),
            which_untrusted,
            VENV_PYTHON,
            os.path.join(INSTALL_DIR, "sbin", "killall.py"),
        ],
        stdout=log_file,
    )

    if killall_success != 0:
        print(f"KILLALL: had to kill {killall_success} process(es)", file=log_file)
    log_file.flush()


# give permissions to all created files to the DAEMON_USER
def untrusted_grant_rwx_access(SUBMITTY_INSTALL_DIR, which_untrusted, my_dir):
    subprocess.call(
        [
            os.path.join(SUBMITTY_INSTALL_DIR, "sbin", "untrusted_execute"),
            which_untrusted,
            "/usr/bin/find",
            my_dir,
            "-user",
            which_untrusted,
            "-exec",
            "/bin/chmod",
            "ugo+rwx",
            "{}",
            ";",
        ]
    )


# Used by packer unpacker
def zip_my_directory(path, zipfilename):
    zipf = zipfile.ZipFile(zipfilename, "w", zipfile.ZIP_DEFLATED)
    for root, _dirs, files in os.walk(path):
        for my_file in files:
            relpath = root[len(path) + 1 :]
            # skip links, because the zip would contain the file that the link points to
            if os.path.islink(os.path.join(root, my_file)):
                continue
            zipf.write(os.path.join(root, my_file), os.path.join(relpath, my_file))
    zipf.close()


# Used by packer unpacker
def unzip_this_file(zipfilename, path):
    if not os.path.exists(zipfilename):
        raise RuntimeError("ERROR: zip file does not exist '", zipfilename, "'")
    zip_ref = zipfile.ZipFile(zipfilename, "r")
    zip_ref.extractall(path)
    zip_ref.close()


# ==================================================================================
#
#  PRE- AND POST-COMMAND FUNCTIONS
#
# ==================================================================================


def pre_command_copy_file(
    config, source_testcase, source_directory, destination_testcase, destination, job_id, tmp_logs
):
    """Handles the cp pre_command."""

    source_testcase = os.path.join(str(os.getcwd()), source_testcase)

    if not os.path.isdir(source_testcase):
        raise RuntimeError("ERROR: The directory {0} does not exist.".format(source_testcase))

    if not os.path.isdir(destination_testcase):
        raise RuntimeError("ERROR: The directory {0} does not exist.".format(destination_testcase))

    source = os.path.join(source_testcase, source_directory)
    target = os.path.join(destination_testcase, destination)

    # The target without the potential executable.
    target_base = "/".join(target.split("/")[:-1])

    # If the source is a directory, we copy the entire thing into the
    # target.
    if os.path.isdir(source):
        # We must copy from directory to directory
        copy_contents_into(config, job_id, source, target, tmp_logs)

    # Separate ** and * for simplicity.
    elif "**" not in source:
        # Grab all of the files that match the pattern
        files = glob.glob(source, recursive=True)

        # The target base must exist in order for a copy to occur
        if target_base != "" and not os.path.isdir(target_base):
            raise RuntimeError("ERROR: The directory {0} does not exist.".format(target_base))
        # Copy every file. This works whether target exists (is a directory) or does not (is a target file)
        for file in files:
            try:
                shutil.copy(file, target)
            except Exception as e:
                traceback.print_exc()
                config.logger.log_message(
                    f"Pre Command could not perform copy: {file} -> {target}", job_id=job_id
                )
    else:
        # Everything after the first **.
        source_base = source[: source.find("**")]
        # The full target must exist (we must be moving to a directory.)
        if not os.path.isdir(target):
            raise RuntimeError("ERROR: The directory {0} does not exist.".format(target))

        # Grab all of the files that match the pattern.
        files = glob.glob(source, recursive=True)

        # For every file matched
        for file_source in files:
            file_target = os.path.join(target, file_source.replace(source_base, ""))
            # Remove the file path.
            file_target_dir = "/".join(file_target.split("/")[:-1])
            # If the target directory doesn't exist, create it.
            if not os.path.isdir(file_target_dir):
                os.makedirs(file_target_dir)
            # Copy.
            try:
                shutil.copy(file_source, file_target)
            except Exception as e:
                traceback.print_exc()
                config.logger.log_message(
                    f"Pre Command could not perform copy: {file_source} -> {file_target}",
                    job_id=job_id,
                )
