"""Migration for TA grading time tracking."""


def up(config, database, semester, course):
    database.execute("""
        CREATE TABLE IF NOT EXISTS ta_grading_time (
            session_id character varying(64) PRIMARY KEY,
            g_id character varying(255) NOT NULL REFERENCES gradeable (g_id) ON DELETE CASCADE,
            submitter_id character varying(255) NOT NULL,
            grader_id character varying(255) NOT NULL UNIQUE REFERENCES users (user_id) ON DELETE CASCADE,
            opened_at timestamp with time zone NOT NULL,
            last_activity_at timestamp with time zone NOT NULL,
            activity_confirmed boolean NOT NULL DEFAULT true
        )
    """)
    database.execute("""
        CREATE TABLE IF NOT EXISTS ta_grading_time_totals (
            g_id character varying(255) NOT NULL REFERENCES gradeable (g_id) ON DELETE CASCADE,
            submitter_id character varying(255) NOT NULL,
            grader_id character varying(255) NOT NULL REFERENCES users (user_id) ON DELETE CASCADE,
            total_seconds numeric NOT NULL DEFAULT 0,
            PRIMARY KEY (g_id, submitter_id, grader_id),
            CHECK (total_seconds >= 0)
        )
    """)
    database.execute("""
        CREATE INDEX IF NOT EXISTS ta_grading_time_totals_g_id_grader_id_idx
            ON ta_grading_time_totals (g_id, grader_id)
    """)


def down(config, database, semester, course):
    database.execute("DROP TABLE IF EXISTS ta_grading_time_totals")
    database.execute("DROP TABLE IF EXISTS ta_grading_time")
