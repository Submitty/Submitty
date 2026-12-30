import importlib.util
import json
import os
import tempfile
import unittest
from pathlib import Path
from unittest.mock import mock_open, patch

from sqlalchemy import create_engine, text
from submitty_utils import db_utils

SCRIPT = Path(__file__).resolve().parents[2] / "adduser_course.py"


def load_script():
    """Import sbin/adduser_course.py without an installed database.json."""
    config = {
        "database_host": "localhost",
        "database_port": 5432,
        "database_user": "user",
        "database_password": "password",
    }
    spec = importlib.util.spec_from_file_location("adduser_course", SCRIPT)
    module = importlib.util.module_from_spec(spec)
    with patch("builtins.open", mock_open(read_data=json.dumps(config))):
        spec.loader.exec_module(module)
    return module


class TestAddUserCourse(unittest.TestCase):
    def setUp(self):
        self.script = load_script()
        self.tmp = tempfile.TemporaryDirectory()
        self.conn_str = "sqlite:///" + os.path.join(self.tmp.name, "submitty.db")
        self.engine = create_engine(self.conn_str)
        with self.engine.begin() as db:
            db.execute(text("CREATE TABLE users (user_id TEXT PRIMARY KEY)"))
            db.execute(text("CREATE TABLE courses (term TEXT, course TEXT)"))
            db.execute(
                text(
                    "CREATE TABLE courses_users (term TEXT, course TEXT, user_id TEXT,"
                    " user_group INTEGER, registration_section TEXT)"
                )
            )
            db.execute(text("INSERT INTO users VALUES ('student'), ('other')"))
            db.execute(
                text(
                    "INSERT INTO courses VALUES ('f26', 'csci1100'), ('f26', 'csci1200'),"
                    " ('s26', 'csci1100')"
                )
            )
            db.execute(
                text(
                    "INSERT INTO courses_users VALUES"
                    " ('f26', 'csci1100', 'student', 4, '1'),"
                    " ('f26', 'csci1200', 'student', 4, '2'),"
                    " ('s26', 'csci1100', 'student', 4, '3'),"
                    " ('f26', 'csci1100', 'other', 4, '4')"
                )
            )

    def tearDown(self):
        self.engine.dispose()
        self.tmp.cleanup()

    def run_script(self, *args):
        with (
            patch("sys.argv", ["adduser_course.py", *args]),
            patch.object(db_utils, "generate_connect_string", return_value=self.conn_str),
        ):
            self.script.main()

    def sections(self):
        with self.engine.connect() as db:
            rows = db.execute(
                text("SELECT term, course, user_id, registration_section FROM courses_users")
            )
            return {(term, course, user): section for term, course, user, section in rows}

    def test_update_only_changes_the_given_course(self):
        expected = self.sections()

        self.run_script("student", "f26", "csci1100", "5")

        expected[("f26", "csci1100", "student")] = "5"
        self.assertEqual(expected, self.sections())

    def test_update_without_section_only_clears_the_given_course(self):
        expected = self.sections()

        self.run_script("student", "f26", "csci1100")

        expected[("f26", "csci1100", "student")] = None
        self.assertEqual(expected, self.sections())


if __name__ == "__main__":
    unittest.main()
