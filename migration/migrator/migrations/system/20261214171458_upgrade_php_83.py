"""
Upgrade PHP from 8.2 to 8.3.

Installs the 8.3 version of each installed PHP 8.2 package from packages.sury.org,
copies the PHP configuration over, and removes PHP 8.2.
"""

import os
import shutil
import subprocess
from pathlib import Path


def up(config):
    """
    Run up migration.

    :param config: Object holding configuration details about Submitty
    :type config: migrator.config.Config
    """
    switch_php("8.2", "8.3")


def down(config):
    """
    Run down migration (rollback).

    :param config: Object holding configuration details about Submitty
    :type config: migrator.config.Config
    """
    switch_php("8.3", "8.2")


def switch_php(old, new):
    """Replace the installed PHP `old` packages with their PHP `new` versions."""
    result = subprocess.run(
        ["dpkg-query", "-W", "-f", "${db:Status-Status} ${Package}\n", f"php{old}*"],
        capture_output=True,
        text=True,
        check=False,
    )
    old_packages = [
        line.split()[1] for line in result.stdout.splitlines() if line.startswith("installed ")
    ]
    if not old_packages:
        return
    new_packages = [package.replace(old, new, 1) for package in old_packages]
    old_dir = Path("/etc/php", old)
    new_dir = Path("/etc/php", new)

    # A Submitty pool left from an earlier install of PHP `new` (e.g. before a rollback) would
    # keep its php-fpm from starting while the php-fpm of PHP `old` still serves that pool.
    (new_dir / "fpm/pool.d/submitty.conf").unlink(missing_ok=True)
    env = os.environ.copy()
    env["DEBIAN_FRONTEND"] = "noninteractive"
    subprocess.run(["apt-get", "update", "-qq"], env=env, check=False)
    subprocess.run(["apt-get", "install", "-qqy", *new_packages], env=env, check=True)

    # Submitty's php.ini settings and php-fpm pool, and module settings (e.g. xdebug on dev VMs)
    files = ["fpm/php.ini", "fpm/pool.d/submitty.conf"]
    files += [f"mods-available/{ini.name}" for ini in (new_dir / "mods-available").glob("*.ini")]
    for file in files:
        if (old_dir / file).is_file():
            shutil.copy(old_dir / file, new_dir / file)

    subprocess.run(["apt-get", "remove", "-qqy", *old_packages], env=env, check=True)
    if f"php{new}-fpm" in new_packages:
        subprocess.run(["systemctl", "restart", f"php{new}-fpm"], check=True)
