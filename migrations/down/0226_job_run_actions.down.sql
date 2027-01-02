-- The reverse of 0226_job_run_actions.sql: run by hand (psql -f) together with the code before it, after bin/backup.sh. Not applied
-- by the migrator.
BEGIN;
ALTER TABLE job_runs DROP COLUMN actions;
DELETE FROM schema_migrations WHERE version = 226;
COMMIT;
