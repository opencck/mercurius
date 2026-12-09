-- Secrets and keys, as the glossary names them: the keys of the WebSocket API are ws_api_keys, the one-time codes that
-- connect a machine are enroll_codes. One migration in a transaction; the reverse one lies in migrations/down/ and is
-- not run by itself.
-- spec: brief/glossary.md#секреты-и-ключи-в7
ALTER TABLE api_keys RENAME TO ws_api_keys;
ALTER TABLE machine_codes RENAME TO enroll_codes;

-- the names of indexes, sequences and constraints follow the tables
DO $$
DECLARE r record;
DECLARE renamed text;
BEGIN
    FOR r IN SELECT c.relname AS name, c.relkind AS kind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = current_schema() AND c.relkind IN ('i', 'S') AND c.relname ~ '^(api_keys|machine_codes)_' LOOP
        renamed := regexp_replace(regexp_replace(r.name, '^api_keys_', 'ws_api_keys_'), '^machine_codes_', 'enroll_codes_');
        IF r.kind = 'S' THEN
            EXECUTE format('ALTER SEQUENCE %I RENAME TO %I', r.name, renamed);
        ELSE
            EXECUTE format('ALTER INDEX %I RENAME TO %I', r.name, renamed);
        END IF;
    END LOOP;
    FOR r IN SELECT con.conname AS name, cl.relname AS tab FROM pg_constraint con JOIN pg_class cl ON cl.oid = con.conrelid
             JOIN pg_namespace n ON n.oid = cl.relnamespace
             WHERE n.nspname = current_schema() AND con.contype NOT IN ('p', 'u') AND con.conname ~ '^(api_keys|machine_codes)_' LOOP
        renamed := regexp_replace(regexp_replace(r.name, '^api_keys_', 'ws_api_keys_'), '^machine_codes_', 'enroll_codes_');
        EXECUTE format('ALTER TABLE %I RENAME CONSTRAINT %I TO %I', r.tab, r.name, renamed);
    END LOOP;
END $$;
