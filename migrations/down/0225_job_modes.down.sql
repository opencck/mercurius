-- The reverse of 0225_job_modes.sql: run by hand (psql -f) together with the code before it, after bin/backup.sh. Not applied
-- by the migrator.
BEGIN;
ALTER TABLE jobs DROP COLUMN no_model, DROP COLUMN on_change, DROP COLUMN check_hash, DROP COLUMN tools, DROP COLUMN skills;
DELETE FROM schema_migrations WHERE version = 225;
COMMIT;
