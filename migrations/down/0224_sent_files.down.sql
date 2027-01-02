-- The reverse of 0224_sent_files.sql: run by hand (psql -f) together with the code before it, after bin/backup.sh. Not
-- applied by the migrator.
BEGIN;
DROP TABLE sent_files;
DELETE FROM schema_migrations WHERE version = 224;
COMMIT;
