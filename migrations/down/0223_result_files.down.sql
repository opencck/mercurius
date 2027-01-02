-- The reverse of 0223_result_files.sql: run by hand (psql -f) together with the code before it, after bin/backup.sh. Not
-- applied by the migrator.
BEGIN;
DROP TABLE result_files;
DELETE FROM schema_migrations WHERE version = 223;
COMMIT;
