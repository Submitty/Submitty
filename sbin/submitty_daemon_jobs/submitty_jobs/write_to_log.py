#!/usr/bin/env python3

"""Logging module for bulk uploads."""

import fcntl
import json
import os
import stat
import tempfile


def write_to_log(log_file_path, msg, newline=True):
    """Lock and write to a given file, creates the file if it doesn't exist."""
    # create log file descriptor if it doesn't exist, if it does continue as normal
    log_fd = ""
    try:
        # create the log file descriptor and lock it
        log_fd = os.open(log_file_path, os.O_CREAT | os.O_EXCL | os.O_WRONLY)
        fcntl.flock(log_fd, fcntl.LOCK_EX)

        # write to to the file, this will unlock when we're done with it
        with os.fdopen(log_fd, "w") as file:
            file.write(msg)
    except Exception:
        # log file exists, open it in append mode and lock it
        log_fd = os.open(log_file_path, os.O_APPEND | os.O_WRONLY)
        fcntl.flock(log_fd, fcntl.LOCK_EX)

        with os.fdopen(log_fd, "a") as file:
            if newline:
                msg = "\n" + msg
            file.write(msg)


def write_to_json(json_path, json_data):
    """Lock and atomically update a json file, create it if it doesn't exist."""
    abs_json_path = os.path.abspath(json_path)
    parent_dir = os.path.dirname(abs_json_path)
    tmp_path = None

    dir_fd = os.open(parent_dir, os.O_RDONLY)
    try:
        fcntl.flock(dir_fd, fcntl.LOCK_EX)

        if os.path.exists(abs_json_path):
            mode = stat.S_IMODE(os.stat(abs_json_path).st_mode)
            with open(abs_json_path, "r", encoding="utf-8") as file:
                data = json.load(file)
            data.update(json_data)
        else:
            mode = stat.S_IRUSR | stat.S_IWUSR | stat.S_IRGRP | stat.S_IWGRP
            data = dict(json_data)

        with tempfile.NamedTemporaryFile(
            mode="w",
            dir=parent_dir,
            prefix=f".{os.path.basename(abs_json_path)}.",
            suffix=".tmp",
            delete=False,
            encoding="utf-8",
        ) as tmp_file:
            tmp_path = tmp_file.name
            json.dump(data, tmp_file, sort_keys=True, indent=4)
            tmp_file.flush()
            os.fsync(tmp_file.fileno())

        os.chmod(tmp_path, mode)
        os.replace(tmp_path, abs_json_path)
        tmp_path = None
        os.fsync(dir_fd)
    finally:
        if tmp_path is not None:
            try:
                os.unlink(tmp_path)
            except FileNotFoundError:
                pass
        os.close(dir_fd)
