"""
Get PHP from packages.sury.org instead of ppa:ondrej/php.

ppa:ondrej/php is frozen and no longer receives updates. The same packages are
now published at https://packages.sury.org/php/ (see its README.txt). The
installed PHP packages are left as they are and get their updates from
packages.sury.org from now on.
"""

import os
import platform
import subprocess
import tempfile
from pathlib import Path

SURY_KEYRING_DEB = "https://packages.sury.org/debsuryorg-archive-keyring.deb"
SURY_KEYRING = "/usr/share/keyrings/debsuryorg-archive-keyring.gpg"
SURY_SOURCES = Path("/etc/apt/sources.list.d/php.list")


def up(config):
    """
    Run up migration.

    :param config: Object holding configuration details about Submitty
    :type config: migrator.config.Config
    """
    env = os.environ.copy()
    env["DEBIAN_FRONTEND"] = "noninteractive"

    with tempfile.TemporaryDirectory() as tmp:
        deb = Path(tmp) / "debsuryorg-archive-keyring.deb"
        subprocess.run(["curl", "-fsSLo", deb, SURY_KEYRING_DEB], check=True)
        subprocess.run(["dpkg", "-i", deb], env=env, check=True)

    codename = platform.freedesktop_os_release()["VERSION_CODENAME"]
    SURY_SOURCES.write_text(
        f"deb [signed-by={SURY_KEYRING}] https://packages.sury.org/php/ {codename} main\n"
    )
    # Submitty's umask 027 would leave it unreadable to apt run by other users
    SURY_SOURCES.chmod(0o644)

    # Remove the PPA, which add-apt-repository put in its own file
    for path in Path("/etc/apt/sources.list.d").glob("ondrej-ubuntu-php-*.list"):
        path.unlink()

    subprocess.run(["apt-get", "update", "-qq"], env=env, check=False)


def down(config):
    """
    Run down migration (rollback).

    :param config: Object holding configuration details about Submitty
    :type config: migrator.config.Config
    """
    print("Keeping packages.sury.org: ppa:ondrej/php is frozen, so it is not added back")
