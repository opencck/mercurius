-- The reverse of 0157_project_brief.sql: run by hand (psql -f) together with the code before it, after
-- bin/backup.sh. Not applied by the migrator: it reads only the .sql files of migrations/ itself.
BEGIN;
ALTER TABLE projects RENAME COLUMN brief TO card;
DELETE FROM schema_migrations WHERE version = 157;
COMMIT;
