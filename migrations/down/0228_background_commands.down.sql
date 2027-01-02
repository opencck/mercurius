-- The reverse of 0228_background_commands.sql: run by hand (psql -f) together with the code before it, after
-- bin/backup.sh. Not applied by the migrator.
BEGIN;
DROP TABLE background_commands;
DELETE FROM schema_migrations WHERE version = 228;
COMMIT;
