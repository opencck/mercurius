-- The reverse of 0235_spend_by_conversation.sql: run by hand (psql -f) together with the code before it, after bin/backup.sh.
-- Not applied by the migrator.
BEGIN;
DROP INDEX IF EXISTS runs_by_conversation;
DROP INDEX IF EXISTS llm_calls_loose_by_conversation;
DELETE FROM schema_migrations WHERE version = 235;
COMMIT;
