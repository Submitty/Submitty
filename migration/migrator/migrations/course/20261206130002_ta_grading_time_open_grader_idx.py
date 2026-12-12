"""Index active TA grading sessions by grader."""


def up(config, database, semester, course):
    database.execute("""
        CREATE INDEX IF NOT EXISTS ta_grading_time_open_grader_id_idx
            ON ta_grading_time (grader_id)
            WHERE closed_at IS NULL
    """)


def down(config, database, semester, course):
    database.execute("""
        DROP INDEX IF EXISTS ta_grading_time_open_grader_id_idx
    """)
