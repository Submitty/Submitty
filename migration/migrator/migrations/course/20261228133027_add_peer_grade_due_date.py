"""Migration for a given Submitty course database."""


def up(config, database, semester, course):
    """
    Run up migration.

    :param config: Object holding configuration details about Submitty
    :type config: migrator.config.Config
    :param database: Object for interacting with given database for environment
    :type database: migrator.db.Database
    :param semester: Semester of the course being migrated
    :type semester: str
    :param course: Code of course being migrated
    :type course: str
    """
    database.execute("""
        ALTER TABLE electronic_gradeable
        ADD COLUMN IF NOT EXISTS eg_peer_grade_due_date timestamp(6) with time zone;
    """)
    database.execute("""
        ALTER TABLE electronic_gradeable
        DROP CONSTRAINT IF EXISTS eg_peer_grade_due_date_max;
    """)
    database.execute("""
        ALTER TABLE electronic_gradeable
        ADD CONSTRAINT eg_peer_grade_due_date_max
        CHECK (eg_peer_grade_due_date <= '9999-03-01 00:00:00-05'::timestamp with time zone);
    """)


def down(config, database, semester, course):
    """
    Run down migration (rollback).

    :param config: Object holding configuration details about Submitty
    :type config: migrator.config.Config
    :param database: Object for interacting with given database for environment
    :type database: migrator.db.Database
    :param semester: Semester of the course being migrated
    :type semester: str
    :param course: Code of course being migrated
    :type course: str
    """
    database.execute("""
        ALTER TABLE electronic_gradeable
        DROP CONSTRAINT IF EXISTS eg_peer_grade_due_date_max;
    """)
    database.execute("""
        ALTER TABLE electronic_gradeable
        DROP COLUMN IF EXISTS eg_peer_grade_due_date;
    """)
