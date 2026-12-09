-- The reverse of 0161_secret_names.sql: run by hand (psql -f) together with the code before it, after bin/backup.sh.
-- Not applied by the migrator: it reads only the .sql files of migrations/ itself.
BEGIN;
DO $$
DECLARE r record;
DECLARE renamed text;
BEGIN
    FOR r IN SELECT con.conname AS name, cl.relname AS tab FROM pg_constraint con JOIN pg_class cl ON cl.oid = con.conrelid
             JOIN pg_namespace n ON n.oid = cl.relnamespace
             WHERE n.nspname = current_schema() AND con.contype NOT IN ('p', 'u') AND con.conname ~ '^(ws_api_keys|enroll_codes)_' LOOP
        renamed := regexp_replace(regexp_replace(r.name, '^ws_api_keys_', 'api_keys_'), '^enroll_codes_', 'machine_codes_');
        EXECUTE format('ALTER TABLE %I RENAME CONSTRAINT %I TO %I', r.tab, r.name, renamed);
    END LOOP;
    FOR r IN SELECT c.relname AS name, c.relkind AS kind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = current_schema() AND c.relkind IN ('i', 'S') AND c.relname ~ '^(ws_api_keys|enroll_codes)_' LOOP
        renamed := regexp_replace(regexp_replace(r.name, '^ws_api_keys_', 'api_keys_'), '^enroll_codes_', 'machine_codes_');
        IF r.kind = 'S' THEN
            EXECUTE format('ALTER SEQUENCE %I RENAME TO %I', r.name, renamed);
        ELSE
            EXECUTE format('ALTER INDEX %I RENAME TO %I', r.name, renamed);
        END IF;
    END LOOP;
END $$;
ALTER TABLE enroll_codes RENAME TO machine_codes;
ALTER TABLE ws_api_keys RENAME TO api_keys;
DELETE FROM schema_migrations WHERE version = 161;
COMMIT;
