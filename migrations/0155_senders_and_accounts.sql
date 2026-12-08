-- The account of a member in a messenger and the sender a group does not hear, as the glossary names them. The reverse
-- one lies in migrations/down/ and is not run by itself.
-- spec: brief/glossary.md#люди-и-роли-в1
ALTER TABLE channel_identities RENAME TO messenger_accounts;
ALTER TABLE group_ignores RENAME COLUMN who TO sender;
DO $$
DECLARE r record;
BEGIN
    FOR r IN SELECT c.relname AS name FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = current_schema() AND c.relkind = 'i' AND c.relname LIKE 'channel_identities%' LOOP
        EXECUTE format('ALTER INDEX %I RENAME TO %I', r.name, replace(r.name, 'channel_identities', 'messenger_accounts'));
    END LOOP;
    FOR r IN SELECT con.conname AS name, cl.relname AS tab FROM pg_constraint con JOIN pg_class cl ON cl.oid = con.conrelid
             JOIN pg_namespace n ON n.oid = cl.relnamespace
             WHERE n.nspname = current_schema() AND con.contype NOT IN ('p', 'u') AND con.conname LIKE 'channel_identities%' LOOP
        EXECUTE format('ALTER TABLE %I RENAME CONSTRAINT %I TO %I', r.tab, r.name, replace(r.name, 'channel_identities', 'messenger_accounts'));
    END LOOP;
END $$;
