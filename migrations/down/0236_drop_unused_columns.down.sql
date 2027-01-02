-- The reverse of 0236_drop_unused_columns.sql: run by hand (psql -f) together with the code before it. Not applied by the
-- migrator. The columns come back empty: nothing was written into them since 0218 and 0227.
BEGIN;
ALTER TABLE group_talk ADD COLUMN IF NOT EXISTS delivered boolean NOT NULL DEFAULT false;
ALTER TABLE jobs ADD COLUMN IF NOT EXISTS pending_report text;
DELETE FROM schema_migrations WHERE version = 236;
COMMIT;
