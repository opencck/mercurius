-- The reverse of 0234_cleanup_marks.sql: run by hand (psql -f) together with the code before it, after bin/backup.sh.
-- Not applied by the migrator.
BEGIN;
DROP TABLE IF EXISTS cleanup_marks;
DELETE FROM schema_migrations WHERE version = 234;
COMMIT;
