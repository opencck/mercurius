-- The reverse of 0155_senders_and_accounts.sql: run by hand (psql -f) before migrations/down/0154, after bin/backup.sh.
BEGIN;
DO $$
DECLARE r record;
BEGIN
    FOR r IN SELECT con.conname AS name, cl.relname AS tab FROM pg_constraint con JOIN pg_class cl ON cl.oid = con.conrelid
             JOIN pg_namespace n ON n.oid = cl.relnamespace
             WHERE n.nspname = current_schema() AND con.contype NOT IN ('p', 'u') AND con.conname LIKE 'messenger_accounts%' LOOP
        EXECUTE format('ALTER TABLE %I RENAME CONSTRAINT %I TO %I', r.tab, r.name, replace(r.name, 'messenger_accounts', 'channel_identities'));
    END LOOP;
    FOR r IN SELECT c.relname AS name FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = current_schema() AND c.relkind = 'i' AND c.relname LIKE 'messenger_accounts%' LOOP
        EXECUTE format('ALTER INDEX %I RENAME TO %I', r.name, replace(r.name, 'messenger_accounts', 'channel_identities'));
    END LOOP;
END $$;
ALTER TABLE group_ignores RENAME COLUMN sender TO who;
ALTER TABLE messenger_accounts RENAME TO channel_identities;
DELETE FROM schema_migrations WHERE version = 155;
COMMIT;
