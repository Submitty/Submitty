from io import StringIO
import json
from pathlib import Path
import sys
import tempfile
from unittest import TestCase

from submitty_utils import submitty_schema_validator as validator

SCHEMA_PATH = Path(
    Path(__file__).resolve().parent.parent.parent,
    "bin",
    "json_schemas",
    "complete_config_schema.json",
)
CONFIGS_DIR = Path(__file__).resolve().parent / "data" / "complete_configs"


class TestSubmittySchemaValidator(TestCase):
    def setUp(self):
        sys.stdout = StringIO()
        sys.stderr = StringIO()

    def tearDown(self):
        sys.stdout = sys.__stdout__
        sys.stderr = sys.__stderr__

    def test_valid_schemas(self):
        for entry in CONFIGS_DIR.iterdir():
            with self.subTest(f"Validating {entry.name}"):
                validator.validate_complete_config_schema_using_filenames(
                    str(entry), str(SCHEMA_PATH)
                )

    def _validate_with_testcase_limits(self, limits):
        config = json.loads((CONFIGS_DIR / "cpp_hidden_tests.json").read_text())
        config["testcases"][0]["resource_limits"] = limits
        with tempfile.TemporaryDirectory() as tmp_dir:
            config_path = Path(tmp_dir, "complete_config.json")
            config_path.write_text(json.dumps(config))
            validator.validate_complete_config_schema_using_filenames(
                str(config_path), str(SCHEMA_PATH)
            )

    def test_testcase_resource_limits(self):
        self._validate_with_testcase_limits({"RLIMIT_FSIZE": 100000000, "RLIMIT_NPROC": 100})

    def test_testcase_invalid_resource_limits(self):
        with self.assertRaises(validator.SubmittySchemaException):
            self._validate_with_testcase_limits({"RLIMIT_INVALID": 1})
        with self.assertRaises(validator.SubmittySchemaException):
            self._validate_with_testcase_limits({"RLIMIT_FSIZE": -1})
