"""Tests for the system migration increasing PHP post_max_size."""

import importlib.util
from pathlib import Path
import tempfile
import unittest
from unittest.mock import MagicMock, patch

_MIGRATION_PATH = (
    Path(__file__).resolve().parent.parent
    / "migrator"
    / "migrations"
    / "system"
    / "20261211202811_increase_php_post_max_size.py"
)
_SPEC = importlib.util.spec_from_file_location("increase_php_post_max_size", _MIGRATION_PATH)
migration = importlib.util.module_from_spec(_SPEC)
_SPEC.loader.exec_module(migration)


class TestIncreasePhpPostMaxSizeMigration(unittest.TestCase):
    """Unit tests for the increase_php_post_max_size system migration."""

    def test_updates_200m_and_8m_and_preserves_custom_values(self):
        with tempfile.TemporaryDirectory() as tmpdir:
            root = Path(tmpdir)
            ini_200 = root / "8.2" / "fpm" / "php.ini"
            ini_8 = root / "8.3" / "fpm" / "php.ini"
            ini_custom = root / "8.4" / "fpm" / "php.ini"
            missing = root / "8.5" / "fpm" / "php.ini"
            for path in (ini_200, ini_8, ini_custom):
                path.parent.mkdir(parents=True)

            ini_200.write_text("upload_max_filesize = 200M\npost_max_size = 200M ; old\n")
            ini_8.write_text("post_max_size = 8M\n")
            ini_custom.write_text("post_max_size = 500M\n")

            updated = migration._update_php_ini_files([ini_200, ini_8, ini_custom, missing])

            self.assertEqual(updated, [ini_200, ini_8])
            self.assertEqual(
                ini_200.read_text(),
                "upload_max_filesize = 200M\npost_max_size = 250M ; old\n",
            )
            self.assertEqual(ini_8.read_text(), "post_max_size = 250M\n")
            self.assertEqual(ini_custom.read_text(), "post_max_size = 500M\n")

            # Idempotent on subsequent runs.
            self.assertEqual(migration._update_php_ini_files([ini_200, ini_8]), [])

    def test_update_uses_default_glob(self):
        ini_path = Path("/etc/php/8.2/fpm/php.ini")
        with patch.object(migration.glob, "glob", return_value=[]):
            self.assertEqual(migration._update_php_ini_files(), [])
        with patch.object(migration, "_update_php_ini_files", return_value=[ini_path]):
            with patch.object(migration.shutil, "which", return_value="/bin/systemctl"):
                with patch.object(
                    migration.subprocess,
                    "run",
                    side_effect=[MagicMock(returncode=0), MagicMock(returncode=0)],
                ) as mock_run:
                    migration.up(MagicMock())

        self.assertEqual(
            [call.args[0] for call in mock_run.call_args_list],
            [
                ["systemctl", "is-active", "--quiet", "php8.2-fpm"],
                ["systemctl", "reload", "php8.2-fpm"],
            ],
        )

    def test_up_skips_reload_without_systemctl_or_inactive_service(self):
        ini_path = Path("/etc/php/8.2/fpm/php.ini")
        with patch.object(migration, "_update_php_ini_files", return_value=[]):
            with patch.object(migration.subprocess, "run") as mock_run:
                migration.up(MagicMock())
            mock_run.assert_not_called()

        with patch.object(migration, "_update_php_ini_files", return_value=[ini_path]):
            with patch.object(migration.shutil, "which", return_value="/bin/systemctl"):
                with patch.object(
                    migration.subprocess,
                    "run",
                    return_value=MagicMock(returncode=3),
                ) as mock_run:
                    migration.up(MagicMock())
            mock_run.assert_called_once_with(
                ["systemctl", "is-active", "--quiet", "php8.2-fpm"],
                check=False,
            )

    def test_down_is_noop(self):
        self.assertIsNone(migration.down(MagicMock()))
