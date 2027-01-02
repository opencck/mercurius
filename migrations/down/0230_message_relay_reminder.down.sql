-- The reverse of 0230_message_relay_reminder.sql: run by hand (psql -f) together with the code before it, after
-- bin/backup.sh. Not applied by the migrator. Messages that waited for no answer are closed already.
BEGIN;
DROP INDEX message_relays_untold, message_relays_number;
ALTER TABLE message_relays DROP COLUMN message_id, DROP COLUMN expects_reply, DROP COLUMN told_at, DROP COLUMN trusted;
DELETE FROM schema_migrations WHERE version = 230;
COMMIT;
