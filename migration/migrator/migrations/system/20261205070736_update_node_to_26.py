"""Migration for the Submitty system."""

import shutil
import subprocess
from pathlib import Path


def install_node(major):
    """
    Replace the installed Node.js with the given major version from NodeSource.

    Node.js is purged first because apt-get will not downgrade it on rollback.
    Any failure raises, so the migrator does not mark the migration as done and
    it runs again on the next install.

    :param major: Node.js major version to install
    :type major: int
    """
    keyring = Path("/etc/apt/keyrings/nodesource.gpg")
    sources = Path("/etc/apt/sources.list.d/nodesource.list")
    key_url = "https://deb.nodesource.com/gpgkey/nodesource-repo.gpg.key"
    repo_url = f"https://deb.nodesource.com/node_{major}.x"

    if shutil.which("npm"):
        subprocess.run(["npm", "-g", "uninstall", "npm"], check=False)
    subprocess.run(["apt-get", "purge", "nodejs", "-y"], check=True)
    sources.unlink(missing_ok=True)
    keyring.unlink(missing_ok=True)
    key = subprocess.run(["curl", "-fsSL", key_url], check=True, capture_output=True).stdout
    subprocess.run(["gpg", "--batch", "--dearmor", "-o", str(keyring)], input=key, check=True)
    keyring.chmod(0o644)
    sources.write_text(f"deb [signed-by={keyring}] {repo_url} nodistro main\n")
    # Not checked: an error from an unrelated repository would otherwise stop
    # Node.js from being installed. The version check below catches NodeSource.
    subprocess.run(["apt-get", "update"], check=False)
    subprocess.run(["apt-get", "install", "nodejs", "-y"], check=True)

    # apt-get update only warns when it cannot reach a repository, and Ubuntu's
    # own archive also has a nodejs package, so check which one was installed.
    version = subprocess.run(
        ["node", "--version"], check=True, capture_output=True, text=True
    ).stdout.strip()
    if not version.startswith(f"v{major}."):
        raise RuntimeError(f"Expected Node.js {major} from NodeSource, but found {version}")


def up(config):
    """
    Run up migration.

    :param config: Object holding configuration details about Submitty
    :type config: migrator.config.Config
    """
    install_node(26)


def down(config):
    """
    Run down migration (rollback).

    :param config: Object holding configuration details about Submitty
    :type config: migrator.config.Config
    """
    install_node(20)
