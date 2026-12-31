"""Exercise the exit status of the old-email cleanup command."""

import importlib.util
import sys
import types
import unittest
from pathlib import Path
from unittest import mock


SCRIPT = Path(__file__).resolve().parents[2] / "sbin" / "cleanup_old_email.py"


def load_script():
    """Load cleanup_old_email.py with its database dependencies stubbed out."""
    database_queries = types.ModuleType("database_queries")
    database_queries.LOG_FILE = mock.Mock()
    database_queries.setup_db = mock.Mock(return_value=(mock.Mock(), mock.Mock()))

    sqlalchemy = types.ModuleType("sqlalchemy")
    sqlalchemy.text = lambda query: query

    with mock.patch.dict(
        sys.modules,
        {"database_queries": database_queries, "sqlalchemy": sqlalchemy},
    ):
        spec = importlib.util.spec_from_file_location("cleanup_old_email", SCRIPT)
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
    return module


class TestCleanupOldEmail(unittest.TestCase):
    def setUp(self):
        self.module = load_script()

    def run_main(self, args):
        with mock.patch.object(sys, "argv", ["cleanup_old_email.py", *args]):
            self.module.main()

    def test_too_few_days_to_preserve_exits_nonzero(self):
        with self.assertRaises(SystemExit) as caught:
            self.run_main(["6"])
        self.assertEqual(caught.exception.code, 1)

    def test_maximum_to_delete_out_of_range_exits_nonzero(self):
        for maximum in ("9", "100001"):
            with self.subTest(maximum=maximum):
                with self.assertRaises(SystemExit) as caught:
                    self.run_main(["360", maximum])
                self.assertEqual(caught.exception.code, 1)

    def test_database_failure_exits_nonzero(self):
        self.module.database_queries.setup_db.side_effect = RuntimeError("no db")
        with self.assertRaises(SystemExit) as caught:
            self.run_main([])
        self.assertEqual(caught.exception.code, 1)

    def test_valid_arguments_succeed(self):
        with mock.patch.object(self.module, "delete_old_emails") as delete:
            self.run_main(["360", "1000"])
        delete.assert_called_once()
        args = delete.call_args.args
        self.assertEqual(args[1:], (360, 1000))


if __name__ == "__main__":
    unittest.main()
