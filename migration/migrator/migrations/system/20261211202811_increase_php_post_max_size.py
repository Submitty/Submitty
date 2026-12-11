"""Migration for the Submitty system."""

import glob
from pathlib import Path
import re
import shutil
import subprocess

_POST_MAX_SIZE_RE = re.compile(
    r"^([ \t]*post_max_size[ \t]*=[ \t]*)(?:8M|200M)([ \t]*(?:;.*)?)$",
    re.MULTILINE,
)


def _update_php_ini_files(ini_paths=None):
    """Update stock or 200M post_max_size values to 250M and return updated paths."""
    if ini_paths is None:
        ini_paths = sorted(glob.glob("/etc/php/*/fpm/php.ini"))

    updated_paths = []
    for ini_path in ini_paths:
        path = Path(ini_path)
        if not path.is_file():
            continue
        original = path.read_text(encoding="utf-8", errors="ignore")
        updated, count = _POST_MAX_SIZE_RE.subn(r"\g<1>250M\g<2>", original)
        if count > 0 and updated != original:
            path.write_text(updated, encoding="utf-8")
            updated_paths.append(path)
    return updated_paths


def up(config):
    """
    Run up migration.

    :param config: Object holding configuration details about Submitty
    :type config: migrator.config.Config
    """
    updated_paths = _update_php_ini_files()
    if not updated_paths or not shutil.which("systemctl"):
        return

    for ini_path in updated_paths:
        php_version = ini_path.parents[1].name
        service = f"php{php_version}-fpm"
        active = subprocess.run(
            ["systemctl", "is-active", "--quiet", service],
            check=False,
        )
        if active.returncode == 0:
            subprocess.run(["systemctl", "reload", service], check=True)


def down(config):
    """
    Run down migration (rollback).

    :param config: Object holding configuration details about Submitty
    :type config: migrator.config.Config
    """
    pass
