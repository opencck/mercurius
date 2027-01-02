-- The reverse of 0222_memory_forget_marks.sql: run by hand (psql -f) together with the code before it, after
-- bin/backup.sh. Not applied by the migrator.
BEGIN;
DROP TABLE memory_forget_marks;
DELETE FROM schema_migrations WHERE version = 222;
COMMIT;
