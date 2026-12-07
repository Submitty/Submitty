"""Avoid counting sessions whose start response was never acknowledged."""


def up(config, database, semester, course):
    database.execute("""
        ALTER TABLE ta_grading_time
        ADD COLUMN IF NOT EXISTS activity_confirmed boolean NOT NULL DEFAULT true
    """)


def down(config, database, semester, course):
    # Preserve confirmation state so reapplying the migration does not default it to true.
    pass
