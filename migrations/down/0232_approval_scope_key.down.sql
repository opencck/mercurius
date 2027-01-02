-- The reverse of 0232_approval_scope_key.sql: run by hand (psql -f) together with the code before it, after bin/backup.sh.
-- Not applied by the migrator. Take back the grants given by the button first (/grants project N): the code before covers
-- with them every action that is not strict.
BEGIN;
ALTER TABLE approvals DROP COLUMN scope_key;
DELETE FROM schema_migrations WHERE version = 232;
COMMIT;
