"""
Get PHP from packages.sury.org instead of ppa:ondrej/php.

ppa:ondrej/php, where Submitty got PHP until now, is frozen and no longer
receives updates; its packages are published at https://packages.sury.org/php/
instead, a separate APT repository from the same maintainer (see its
README.txt).  That repository is added with its keyring package and the PPA's
entries are commented out, then the package lists are updated.  The installed
PHP packages are left as they are; their updates come from packages.sury.org
from now on.

When it was frozen, the PPA changed its release Label, so apt-get update
rejects it on machines whose package lists are older than that.  The update
here accepts the new label in case a PPA entry is left (e.g. in a deb822
.sources file, which is only reported, not edited).

down() changes nothing: the PPA receives no updates anymore.
"""

import fcntl
import os
import platform
import re
import subprocess
import tempfile
import time
from pathlib import Path

APT_OPTIONS = ["-qqy", "-o", "DPkg::Lock::Timeout=300"]
APT_LISTS_LOCK = Path("/var/lib/apt/lists/lock")
# See https://packages.sury.org/php/README.txt
SURY_KEYRING_DEB = "https://packages.sury.org/debsuryorg-archive-keyring.deb"
SURY_KEYRING = "/usr/share/keyrings/debsuryorg-archive-keyring.gpg"
SURY_SOURCES = Path("/etc/apt/sources.list.d/php.list")
SURY_URI = re.compile(r"https?://packages\.sury\.org/php/?")
PPA_URI = re.compile(r"https?://ppa\.launchpad(content)?\.net/ondrej/php/ubuntu/?")
# Sources files are not guaranteed to be UTF-8; round-trip any other bytes unchanged.
TEXT_IO = {"encoding": "utf-8", "errors": "surrogateescape"}


def up(config):
    """
    Run up migration.

    :param config: Object holding configuration details about Submitty
    :type config: migrator.config.Config
    """
    env = os.environ.copy()
    env["DEBIAN_FRONTEND"] = "noninteractive"
    use_sury_repository(env)
    update_package_lists(env)


def down(config):
    """
    Run down migration (rollback).

    :param config: Object holding configuration details about Submitty
    :type config: migrator.config.Config
    """
    print(
        "Keeping packages.sury.org: ppa:ondrej/php is frozen, so it is not added back", flush=True
    )


def use_sury_repository(env):
    """Get PHP from packages.sury.org instead of ppa:ondrej/php, which is frozen."""
    if not enabled_apt_sources(SURY_URI):
        if not Path(SURY_KEYRING).is_file():
            install_sury_keyring(env)
        codename = platform.freedesktop_os_release()["VERSION_CODENAME"]
        SURY_SOURCES.write_text(
            f"deb [signed-by={SURY_KEYRING}] https://packages.sury.org/php/ {codename} main\n"
        )
        # Make it world-readable like other APT sources. Submitty's umask 027 would leave other
        # users unable to read it, so apt run by them (e.g. a monitoring check for updates)
        # would ignore packages.sury.org.
        SURY_SOURCES.chmod(0o644)
        print(f"Added https://packages.sury.org/php/ to {SURY_SOURCES}", flush=True)

    # apt reports one of several identical entries, so repeat until no more can be disabled.
    entries = enabled_apt_sources(PPA_URI)
    while (left := disable_apt_sources(entries)) != entries:
        entries = enabled_apt_sources(PPA_URI)
    # Not fatal: apt prefers the newer packages.sury.org builds even with the PPA enabled.
    for entry in left:
        print(f"WARNING: remove the frozen ppa:ondrej/php from {entry}", flush=True)


def install_sury_keyring(env):
    """Install the debsuryorg-archive-keyring package that packages.sury.org is signed with."""
    # apt-helper and apt-get follow apt's settings (e.g. a proxy), and apt-get, unlike dpkg -i,
    # waits for other apt processes. The download stays in a directory only root can access.
    as_root = ["-o", "APT::Sandbox::User=root"]
    with tempfile.TemporaryDirectory() as tmp:
        deb = Path(tmp) / "debsuryorg-archive-keyring.deb"
        download = subprocess.run(
            ["/usr/lib/apt/apt-helper", *as_root, "download-file", SURY_KEYRING_DEB, str(deb)],
            env=env,
            check=False,
        )
        if download.returncode != 0:
            raise RuntimeError(
                f"Could not download {SURY_KEYRING_DEB}, so nothing was changed. "
                "Rerun the migration once it can be downloaded."
            )
        subprocess.run(
            ["apt-get", "install", *APT_OPTIONS, *as_root, str(deb)], env=env, check=True
        )


def disable_apt_sources(entries):
    """Comment out one-line APT sources entries ("file:line"); return the entries left enabled."""
    left = []
    for entry in entries:
        name, _, number = entry.rpartition(":")
        path = Path(name)
        if path.suffix != ".list" or not number.isdigit():
            left.append(entry)
            continue
        # Split like apt, which counts only "\n" as a line break (newline="" keeps any "\r").
        with path.open(newline="", **TEXT_IO) as file:
            lines = file.read().split("\n")
        lines[int(number) - 1] = "# " + lines[int(number) - 1]
        with path.open("w", newline="", **TEXT_IO) as file:
            file.write("\n".join(lines))
        print(f"Disabled ppa:ondrej/php in {entry}", flush=True)
    return left


def enabled_apt_sources(uri):
    """Return the APT sources entries ("file:line") of the repositories matching `uri`."""
    result = subprocess.run(
        ["apt-get", "indextargets", "--no-release-info", "--format", "$(REPO_URI) $(SOURCESENTRY)"],
        capture_output=True,
        text=True,
        check=False,
    )
    # Without this, unreadable sources would look like sources without any entries.
    if result.returncode != 0:
        raise RuntimeError(
            f"apt-get could not list the APT sources:\n{result.stderr.strip()}\n"
            "Fix these errors and rerun the migration."
        )
    entries = set()
    for line in result.stdout.splitlines():
        repo, _, entry = line.partition(" ")
        if uri.fullmatch(repo):
            entries.add(entry)
    return sorted(entries)


def update_package_lists(env):
    """Run apt-get update, warning if not every package list could be refreshed."""
    wait_for_apt_lists()
    # Accept a repository changing only its label (as ppa:ondrej/php did when it was frozen), in
    # case a PPA entry is left: apt-get otherwise stops updating it. Other changes still fail.
    result = subprocess.run(
        ["apt-get", "update", "-qq", "--error-on=any", "--allow-releaseinfo-change-label"],
        env=env,
        check=False,
    )
    if result.returncode != 0:
        print(
            "WARNING: apt-get update failed, so apt's package lists may be out of date", flush=True
        )


def wait_for_apt_lists(timeout=300):
    """Wait for other apt processes (e.g. apt-daily after boot) to release apt's package lists."""
    # apt-get update fails at once while they are locked: DPkg::Lock::Timeout only covers dpkg.
    with APT_LISTS_LOCK.open("a") as lock:
        for attempt in range(timeout // 5):
            try:
                fcntl.lockf(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            except OSError:
                if attempt == 0:
                    print(
                        "Waiting for another apt process to release the package lists", flush=True
                    )
                time.sleep(5)
            else:
                fcntl.lockf(lock, fcntl.LOCK_UN)
                return
