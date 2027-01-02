-- The reverse of 0229_approval_choice_and_status.sql: run by hand (psql -f) together with the code before it, after
-- bin/backup.sh. Not applied by the migrator.
BEGIN;
ALTER TABLE approvals DROP COLUMN status_message_id, DROP COLUMN choice;
DELETE FROM schema_migrations WHERE version = 229;
COMMIT;
