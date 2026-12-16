"""Tests for execution environment status verification."""

import os
from pathlib import Path
import pwd
import tempfile
import unittest
from unittest import mock

from autograder import config
from autograder.execution_environments import (
    container_network,
    jailed_sandbox,
    secure_execution_environment,
)


class TestVerifyExecutionStatus(unittest.TestCase):
    """Tests for SecureExecutionEnvironment.verify_execution_status and its call sites."""

    def setUp(self):
        self.temp_dir = tempfile.TemporaryDirectory()
        self.install_dir = os.path.join(self.temp_dir.name, "install")
        self.config_dir = os.path.join(self.install_dir, "config")
        self.log_dir = os.path.join(self.temp_dir.name, "logs")
        self.trace_dir = os.path.join(self.temp_dir.name, "traces")
        self.autograding_dir = os.path.join(self.temp_dir.name, "work")

        os.makedirs(self.config_dir)
        os.makedirs(self.log_dir)
        os.makedirs(self.trace_dir)
        os.makedirs(os.path.join(self.autograding_dir, "TMP_SUBMISSION", "tmp_logs"))

        self.complete_config = {"autograding": {}}
        self.testcase_info = {}

    def tearDown(self):
        self.temp_dir.cleanup()

    def _make_config(self, submitty_dict=None, submitty_users_dict=None):
        return config.Config(
            submitty={"submitty_install_dir": self.install_dir}
            if submitty_dict is None
            else submitty_dict,
            database={},
            submitty_users={"daemon_uid": os.getuid()}
            if submitty_users_dict is None
            else submitty_users_dict,
            log_path=Path(self.log_dir),
            error_path=Path(self.trace_dir),
            job_id="TEST_JOB",
        )

    def _make_env(self, env_cls, cfg=None, is_test_environment=False):
        if cfg is None:
            cfg = self._make_config()
        return env_cls(
            cfg,
            "TEST_JOB",
            "untrusted00",
            "test01",
            False,
            False,
            self.complete_config,
            self.testcase_info,
            self.autograding_dir,
            self.log_dir,
            self.trace_dir,
            is_test_environment,
        )

    def test_production_succeeds_with_valid_config_and_daemon_uid(self):
        env = self._make_env(
            secure_execution_environment.SecureExecutionEnvironment,
            is_test_environment=False,
        )
        env.verify_execution_status()

    def test_production_fails_when_config_dir_missing(self):
        missing_install = os.path.join(self.temp_dir.name, "missing_install")
        cfg = self._make_config(submitty_dict={"submitty_install_dir": missing_install})
        env = self._make_env(
            secure_execution_environment.SecureExecutionEnvironment,
            cfg=cfg,
            is_test_environment=False,
        )
        with self.assertRaisesRegex(RuntimeError, "configuration directory"):
            env.verify_execution_status()

    def test_production_fails_when_daemon_uid_missing(self):
        cfg = self._make_config(submitty_users_dict={})
        env = self._make_env(
            secure_execution_environment.SecureExecutionEnvironment,
            cfg=cfg,
            is_test_environment=False,
        )
        with self.assertRaisesRegex(RuntimeError, "daemon_uid"):
            env.verify_execution_status()

    def test_production_fails_when_submitty_users_is_none(self):
        cfg = self._make_config(submitty_users_dict=None)
        setattr(cfg, "submitty_users", None)
        env = self._make_env(
            secure_execution_environment.SecureExecutionEnvironment,
            cfg=cfg,
            is_test_environment=False,
        )
        with self.assertRaisesRegex(RuntimeError, "daemon_uid"):
            env.verify_execution_status()

    def test_production_fails_when_uid_does_not_match_daemon_uid(self):
        wrong_uid = os.getuid() + 1
        cfg = self._make_config(submitty_users_dict={"daemon_uid": wrong_uid})
        env = self._make_env(
            secure_execution_environment.SecureExecutionEnvironment,
            cfg=cfg,
            is_test_environment=False,
        )
        with self.assertRaisesRegex(RuntimeError, "submitty_daemon"):
            env.verify_execution_status()

    def test_invalid_is_test_environment_type_fails(self):
        env = self._make_env(
            secure_execution_environment.SecureExecutionEnvironment,
            is_test_environment=True,
        )
        env.is_test_environment = "false"
        with self.assertRaises(ValueError):
            env.verify_execution_status()

    def test_test_environment_succeeds_in_checkout(self):
        cfg = self._make_config(submitty_dict={}, submitty_users_dict={})
        env = self._make_env(
            secure_execution_environment.SecureExecutionEnvironment,
            cfg=cfg,
            is_test_environment=True,
        )
        env.verify_execution_status()

    def test_test_environment_fails_when_installed_config_dir_exists(self):
        cfg = self._make_config(submitty_dict={}, submitty_users_dict={})
        env = self._make_env(
            secure_execution_environment.SecureExecutionEnvironment,
            cfg=cfg,
            is_test_environment=True,
        )
        real_isdir = os.path.isdir
        installed_config = os.path.realpath(
            os.path.join(
                os.path.dirname(os.path.realpath(secure_execution_environment.__file__)),
                "..",
                "..",
                "..",
                "config",
            )
        )

        def fake_isdir(path):
            if os.path.realpath(path) == installed_config:
                return True
            return real_isdir(path)

        with mock.patch("os.path.isdir", side_effect=fake_isdir):
            with self.assertRaisesRegex(RuntimeError, "test environment"):
                env.verify_execution_status()

    def test_test_environment_fails_when_running_as_configured_daemon_user(self):
        current_user = pwd.getpwuid(os.getuid()).pw_name
        cfg = self._make_config(
            submitty_users_dict={
                "daemon_uid": os.getuid(),
                "daemon_user": current_user,
            }
        )
        env = self._make_env(
            secure_execution_environment.SecureExecutionEnvironment,
            cfg=cfg,
            is_test_environment=True,
        )
        with self.assertRaisesRegex(RuntimeError, "test environment"):
            env.verify_execution_status()

    def test_test_environment_allows_temp_config_when_daemon_user_does_not_match(self):
        cfg = self._make_config(
            submitty_users_dict={
                "daemon_uid": os.getuid(),
                "daemon_user": "nonexistent_submitty_daemon_test_user",
            }
        )
        env = self._make_env(
            secure_execution_environment.SecureExecutionEnvironment,
            cfg=cfg,
            is_test_environment=True,
        )
        env.verify_execution_status()

    @mock.patch("autograder.execution_environments.jailed_sandbox.subprocess.call")
    def test_jailed_sandbox_execute_aborts_when_verification_fails(self, mock_call):
        cfg = self._make_config(submitty_users_dict={"daemon_uid": os.getuid() + 1})
        sandbox = self._make_env(
            jailed_sandbox.JailedSandbox,
            cfg=cfg,
            is_test_environment=False,
        )
        result = sandbox.execute("untrusted00", "run.sh", [], mock.MagicMock())
        self.assertEqual(result, -1)
        mock_call.assert_not_called()

    @mock.patch("autograder.execution_environments.jailed_sandbox.os.remove")
    @mock.patch("autograder.execution_environments.jailed_sandbox.signal.signal")
    @mock.patch("autograder.execution_environments.jailed_sandbox.subprocess.call", return_value=0)
    def test_jailed_sandbox_execute_runs_in_valid_test_environment(
        self, mock_call, _mock_signal, _mock_remove
    ):
        cfg = self._make_config(submitty_dict={}, submitty_users_dict={})
        sandbox = self._make_env(
            jailed_sandbox.JailedSandbox,
            cfg=cfg,
            is_test_environment=True,
        )
        result = sandbox.execute("untrusted00", "run.sh", ["--arg"], mock.MagicMock())
        self.assertEqual(result, 0)
        mock_call.assert_called_once()

    @mock.patch(
        "autograder.execution_environments.container_network.getpwnam",
        return_value=mock.MagicMock(pw_uid=2000),
    )
    @mock.patch(
        "autograder.execution_environments.container_network.autograding_utils.cleanup_stale_containers"
    )
    def test_container_network_execute_helper_aborts_when_verification_fails(
        self, mock_cleanup, _mock_getpwnam
    ):
        cfg = self._make_config(submitty_users_dict={"daemon_uid": os.getuid() + 1})
        net = self._make_env(
            container_network.ContainerNetwork,
            cfg=cfg,
            is_test_environment=False,
        )
        with mock.patch.object(net, "create_containers") as mock_create:
            result = net.execute("untrusted00", "run.sh", [], mock.MagicMock())
        self.assertEqual(result, -1)
        mock_cleanup.assert_called_once()
        mock_create.assert_not_called()

    @mock.patch(
        "autograder.execution_environments.container_network.getpwnam",
        return_value=mock.MagicMock(pw_uid=2000),
    )
    def test_container_network_create_containers_raises_when_verification_fails(
        self, _mock_getpwnam
    ):
        cfg = self._make_config(submitty_users_dict={"daemon_uid": os.getuid() + 1})
        net = self._make_env(
            container_network.ContainerNetwork,
            cfg=cfg,
            is_test_environment=False,
        )
        fake_container = mock.MagicMock()
        with self.assertRaises(RuntimeError):
            net.create_containers([fake_container], "run.sh", [])
        fake_container.create.assert_not_called()

    @mock.patch(
        "autograder.execution_environments.container_network.getpwnam",
        return_value=mock.MagicMock(pw_uid=2000),
    )
    @mock.patch("autograder.execution_environments.container_network.Container")
    def test_container_network_execute_random_input_aborts_when_verification_fails(
        self, mock_container_cls, _mock_getpwnam
    ):
        cfg = self._make_config(submitty_users_dict={"daemon_uid": os.getuid() + 1})
        net = self._make_env(
            container_network.ContainerNetwork,
            cfg=cfg,
            is_test_environment=False,
        )
        mock_container_cls.reset_mock()
        result = net.execute_random_input(
            "untrusted00", "run.sh", [], mock.MagicMock(), cwd=self.temp_dir.name
        )
        self.assertEqual(result, -1)
        mock_container_cls.assert_not_called()
