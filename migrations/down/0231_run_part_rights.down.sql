-- The reverse of 0231_run_part_rights.sql: run by hand (psql -f) together with the code before it, after bin/backup.sh. Not
-- applied by the migrator.
BEGIN;
ALTER TABLE runs DROP COLUMN part_rights;
DELETE FROM schema_migrations WHERE version = 231;
COMMIT;
