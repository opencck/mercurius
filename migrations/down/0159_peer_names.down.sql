-- The reverse of 0159_peer_names.sql: run by hand (psql -f) together with the code before it, after bin/backup.sh.
-- Not applied by the migrator: it reads only the .sql files of migrations/ itself.
BEGIN;
DO $$
DECLARE r record;
DECLARE renamed text;
BEGIN
    FOR r IN SELECT con.conname AS name, cl.relname AS tab FROM pg_constraint con JOIN pg_class cl ON cl.oid = con.conrelid
             JOIN pg_namespace n ON n.oid = cl.relnamespace
             WHERE n.nspname = current_schema() AND con.contype NOT IN ('p', 'u')
               AND con.conname ~ '^(outbound_peers|paired_peer_keys|agent_knocks|shared_model_(grants|limits|usage|calls))_' LOOP
        renamed := regexp_replace(r.name, '^(outbound_peers|paired_peer_keys|agent_knocks|shared_model_)', '');
        renamed := CASE
            WHEN r.name ~ '^outbound_peers_' THEN 'peers' || renamed
            WHEN r.name ~ '^paired_peer_keys_' THEN 'agent_keys' || renamed
            WHEN r.name ~ '^agent_knocks_' THEN 'agent_requests' || renamed
            ELSE 'peer_model_' || renamed END;
        EXECUTE format('ALTER TABLE %I RENAME CONSTRAINT %I TO %I', r.tab, r.name, renamed);
    END LOOP;
    FOR r IN SELECT c.relname AS name, c.relkind AS kind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = current_schema() AND c.relkind IN ('i', 'S')
               AND c.relname ~ '^(outbound_peers|paired_peer_keys|agent_knocks|shared_model_(grants|limits|usage|calls))_' LOOP
        renamed := regexp_replace(r.name, '^(outbound_peers|paired_peer_keys|agent_knocks|shared_model_)', '');
        renamed := CASE
            WHEN r.name ~ '^outbound_peers_' THEN 'peers' || renamed
            WHEN r.name ~ '^paired_peer_keys_' THEN 'agent_keys' || renamed
            WHEN r.name ~ '^agent_knocks_' THEN 'agent_requests' || renamed
            ELSE 'peer_model_' || renamed END;
        IF r.kind = 'S' THEN
            EXECUTE format('ALTER SEQUENCE %I RENAME TO %I', r.name, renamed);
        ELSE
            EXECUTE format('ALTER INDEX %I RENAME TO %I', r.name, renamed);
        END IF;
    END LOOP;
END $$;
ALTER TABLE shared_model_calls RENAME TO peer_model_calls;
ALTER TABLE shared_model_usage RENAME TO peer_model_usage;
ALTER TABLE shared_model_limits RENAME TO peer_model_limits;
ALTER TABLE shared_model_grants RENAME TO peer_model_grants;
ALTER TABLE agent_knocks RENAME TO agent_requests;
ALTER TABLE paired_peer_keys RENAME TO agent_keys;
ALTER TABLE outbound_peers RENAME TO peers;
DELETE FROM schema_migrations WHERE version = 159;
COMMIT;
