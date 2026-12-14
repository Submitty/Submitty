#!/usr/bin/env python3

import os
import sqlite3
import sys
import tempfile
import types
import unittest
from unittest.mock import MagicMock

SBIN_DIR = os.path.dirname(os.path.abspath(__file__))
if SBIN_DIR not in sys.path:
    sys.path.insert(0, SBIN_DIR)

# Provide lightweight stubs when optional runtime dependencies are unavailable
# in the local test environment.
if "database_queries" not in sys.modules:
    sys.modules["database_queries"] = MagicMock()

if "sqlalchemy" not in sys.modules:
    sqlalchemy_stub = types.ModuleType("sqlalchemy")
    sqlalchemy_stub.text = lambda query: query
    sys.modules["sqlalchemy"] = sqlalchemy_stub

from delete_expired_sessions import delete_expired_sessions


class SQLiteSessionDB:
    """Adapts SQLAlchemy-style db.execute/commit calls to a sqlite3 connection."""

    def __init__(self, conn):
        self.conn = conn

    def execute(self, query):
        sql = str(query)
        if "WITH deleted AS" in sql and "DELETE FROM sessions" in sql:
            cur = self.conn.execute(
                "DELETE FROM sessions WHERE session_expires < current_timestamp"
            )
            return _SingleValueResult(cur.rowcount)
        return self.conn.execute(sql)

    def commit(self):
        self.conn.commit()


class _SingleValueResult:
    def __init__(self, value):
        self._value = value

    def fetchone(self):
        return (self._value,)


class TestDeleteExpiredSessions(unittest.TestCase):
    def setUp(self):
        self.temp_dir = tempfile.TemporaryDirectory()
        self.db_path = os.path.join(self.temp_dir.name, "sessions.db")
        self.conn = sqlite3.connect(self.db_path)
        self.conn.execute(
            """
            CREATE TABLE sessions (
                session_id TEXT PRIMARY KEY,
                user_id TEXT NOT NULL,
                csrf_token TEXT NOT NULL,
                session_expires TIMESTAMP NOT NULL
            )
            """
        )
        self.conn.execute(
            """
            INSERT INTO sessions (session_id, user_id, csrf_token, session_expires)
            VALUES
                ('expired_1', 'student1', 'tok1', datetime('now', '-2 hours')),
                ('expired_2', 'student2', 'tok2', datetime('now', '-1 minute')),
                ('active_1', 'student3', 'tok3', datetime('now', '+1 hour')),
                ('active_2', 'student4', 'tok4', datetime('now', '+1 day'))
            """
        )
        self.conn.commit()

    def tearDown(self):
        if self.conn is not None:
            self.conn.close()
        self.temp_dir.cleanup()

    def test_deletes_only_expired_sessions_and_returns_count(self):
        deleted_count = delete_expired_sessions(SQLiteSessionDB(self.conn))
        self.assertEqual(deleted_count, 2)

        remaining_ids = [
            row[0]
            for row in self.conn.execute(
                "SELECT session_id FROM sessions ORDER BY session_id"
            ).fetchall()
        ]
        self.assertEqual(remaining_ids, ["active_1", "active_2"])

    def test_deletion_persists_after_closing_connection(self):
        deleted_count = delete_expired_sessions(SQLiteSessionDB(self.conn))
        self.assertEqual(deleted_count, 2)

        self.conn.close()
        self.conn = None

        reopened = sqlite3.connect(self.db_path)
        try:
            remaining_ids = [
                row[0]
                for row in reopened.execute(
                    "SELECT session_id FROM sessions ORDER BY session_id"
                ).fetchall()
            ]
            self.assertEqual(remaining_ids, ["active_1", "active_2"])
        finally:
            reopened.close()


if __name__ == "__main__":
    unittest.main()
