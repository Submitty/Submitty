"""Track activity for TA grading time sessions."""


def up(config, database, semester, course):
    database.execute("""
        ALTER TABLE ta_grading_time
        ADD COLUMN IF NOT EXISTS last_activity_at timestamp with time zone
    """)
    database.execute("""
        UPDATE ta_grading_time
        SET last_activity_at = COALESCE(closed_at, opened_at)
        WHERE last_activity_at IS NULL
    """)
    database.execute("""
        ALTER TABLE ta_grading_time
        ALTER COLUMN last_activity_at SET NOT NULL
    """)


def down(config, database, semester, course):
    database.execute("""
        ALTER TABLE IF EXISTS ta_grading_time
        DROP COLUMN IF EXISTS last_activity_at
    """)
