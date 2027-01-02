-- The reverse of 0233_group_talk_outsider.sql: run by hand (psql -f) together with the code before it, after bin/backup.sh.
-- Not applied by the migrator.
BEGIN;
ALTER TABLE group_talk DROP COLUMN outsider;
DELETE FROM schema_migrations WHERE version = 233;
COMMIT;
