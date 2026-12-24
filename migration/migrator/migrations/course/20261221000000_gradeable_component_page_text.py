"""Allow multiple pages (lists and ranges) per gradeable component."""


def up(config, database, semester, course):
    """
    Run up migration.

    :param config: Object holding configuration details about Submitty
    :type config: migrator.config.Config
    :param database: Object for interacting with given database for environment
    :type database: migrator.db.Database
    :param semester: Semester of the course being migrated
    :type semester: str
    :param course: Name of course being migrated
    :type course: str
    """
    database.execute("""
        ALTER TABLE gradeable_component
        ALTER COLUMN gc_page TYPE text USING gc_page::text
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
    :param course: Name of course being migrated
    :type course: str
    """
    # Keep only the first page of each list, e.g. '3-4,10' -> 3
    database.execute("""
        ALTER TABLE gradeable_component
        ALTER COLUMN gc_page TYPE integer
        USING COALESCE(NULLIF(substring(gc_page FROM '^-?[0-9]+'), '')::integer, 0)
    """)