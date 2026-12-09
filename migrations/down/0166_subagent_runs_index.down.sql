-- The reverse of 0166_subagent_runs_index.sql: run by hand (psql -f) together with the code before it, after bin/backup.sh.
-- Not applied by the migrator: it reads only the .sql files of migrations/ itself.
BEGIN;
ALTER INDEX runs_subagents_by_time RENAME TO runs_workers_by_time;
DELETE FROM schema_migrations WHERE version = 166;
COMMIT;
