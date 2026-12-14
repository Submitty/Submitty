import sys
from pathlib import Path
from unittest.mock import MagicMock

from sqlalchemy import create_engine, text
from sqlalchemy.orm import Session

SBIN_DIR = Path(__file__).resolve().parent.parent / "sbin"
sys.path.insert(0, str(SBIN_DIR))
sys.modules.setdefault("database_queries", MagicMock())

from delete_expired_sessions import delete_expired_sessions  # noqa: E402


class _PostgresToSqliteSession:
    def __init__(self, session: Session):
        self._session = session
        self.committed = False

    def execute(self, statement):
        sql = str(statement)
        if "WITH deleted AS" in sql and "DELETE FROM sessions" in sql:
            res = self._session.execute(
                text("DELETE FROM sessions WHERE session_expires < current_timestamp")
            )
            result = MagicMock()
            result.fetchone.return_value = (res.rowcount,)
            return result
        return self._session.execute(statement)

    def commit(self):
        self._session.commit()
        self.committed = True


def _setup_sessions_db(db_path: Path):
    engine = create_engine(f"sqlite:///{db_path}")
    with engine.begin() as conn:
        conn.execute(
            text(
                """
                CREATE TABLE sessions (
                    session_id TEXT PRIMARY KEY,
                    user_id TEXT NOT NULL,
                    session_expires TIMESTAMP NOT NULL
                )
                """
            )
        )
        conn.execute(
            text(
                """
                INSERT INTO sessions (session_id, user_id, session_expires) VALUES
                    ('expired-1', 'user1', datetime('now', '-2 hours')),
                    ('expired-2', 'user2', datetime('now', '-1 minute')),
                    ('active-1', 'user3', datetime('now', '+1 hour'))
                """
            )
        )
    return engine


def test_delete_expired_sessions_removes_only_expired_and_persists(tmp_path):
    db_path = tmp_path / "sessions.db"
    engine = _setup_sessions_db(db_path)

    with Session(engine) as raw_db:
        db = _PostgresToSqliteSession(raw_db)
        deleted_count = delete_expired_sessions(db)
        assert db.committed is True

    assert deleted_count == 2
    engine.dispose()

    reopened_engine = create_engine(f"sqlite:///{db_path}")
    with Session(reopened_engine) as raw_db:
        remaining = [
            row[0]
            for row in raw_db.execute(
                text("SELECT session_id FROM sessions ORDER BY session_id")
            ).fetchall()
        ]
    reopened_engine.dispose()

    assert remaining == ["active-1"]


def test_delete_expired_sessions_returns_zero_when_none_expired(tmp_path):
    db_path = tmp_path / "sessions_active.db"
    engine = create_engine(f"sqlite:///{db_path}")
    with engine.begin() as conn:
        conn.execute(
            text(
                """
                CREATE TABLE sessions (
                    session_id TEXT PRIMARY KEY,
                    user_id TEXT NOT NULL,
                    session_expires TIMESTAMP NOT NULL
                )
                """
            )
        )
        conn.execute(
            text(
                """
                INSERT INTO sessions (session_id, user_id, session_expires) VALUES
                    ('active-1', 'user1', datetime('now', '+2 hours'))
                """
            )
        )

    with Session(engine) as raw_db:
        db = _PostgresToSqliteSession(raw_db)
        deleted_count = delete_expired_sessions(db)
        assert db.committed is True

    assert deleted_count == 0
    engine.dispose()
