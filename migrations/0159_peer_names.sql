-- The network of agents, as the glossary names it: the peers this agent connects to are outbound peers, the keys of
-- paired peers are paired_peer_keys, an unknown agent that knocks is in agent_knocks, the models shared with peers
-- are shared_model_*. One migration in a transaction; the reverse one lies in migrations/down/ and is not run by
-- itself.
-- spec: brief/glossary.md#агенты-и-сеть-агентов-в5
ALTER TABLE peers RENAME TO outbound_peers;
ALTER TABLE agent_keys RENAME TO paired_peer_keys;
ALTER TABLE agent_requests RENAME TO agent_knocks;
ALTER TABLE peer_model_grants RENAME TO shared_model_grants;
ALTER TABLE peer_model_limits RENAME TO shared_model_limits;
ALTER TABLE peer_model_usage RENAME TO shared_model_usage;
ALTER TABLE peer_model_calls RENAME TO shared_model_calls;

-- the names of indexes, sequences and constraints follow the tables
DO $$
DECLARE r record;
DECLARE renamed text;
BEGIN
    FOR r IN SELECT c.relname AS name, c.relkind AS kind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = current_schema() AND c.relkind IN ('i', 'S')
               AND c.relname ~ '^(peers|agent_keys|agent_requests|peer_model_(grants|limits|usage|calls))_' LOOP
        renamed := regexp_replace(r.name, '^(peers|agent_keys|agent_requests|peer_model_)', '');
        renamed := CASE
            WHEN r.name ~ '^peers_' THEN 'outbound_peers' || renamed
            WHEN r.name ~ '^agent_keys_' THEN 'paired_peer_keys' || renamed
            WHEN r.name ~ '^agent_requests_' THEN 'agent_knocks' || renamed
            ELSE 'shared_model_' || renamed END;
        IF r.kind = 'S' THEN
            EXECUTE format('ALTER SEQUENCE %I RENAME TO %I', r.name, renamed);
        ELSE
            EXECUTE format('ALTER INDEX %I RENAME TO %I', r.name, renamed);
        END IF;
    END LOOP;
    FOR r IN SELECT con.conname AS name, cl.relname AS tab FROM pg_constraint con JOIN pg_class cl ON cl.oid = con.conrelid
             JOIN pg_namespace n ON n.oid = cl.relnamespace
             WHERE n.nspname = current_schema() AND con.contype NOT IN ('p', 'u')
               AND con.conname ~ '^(peers|agent_keys|agent_requests|peer_model_(grants|limits|usage|calls))_' LOOP
        renamed := regexp_replace(r.name, '^(peers|agent_keys|agent_requests|peer_model_)', '');
        renamed := CASE
            WHEN r.name ~ '^peers_' THEN 'outbound_peers' || renamed
            WHEN r.name ~ '^agent_keys_' THEN 'paired_peer_keys' || renamed
            WHEN r.name ~ '^agent_requests_' THEN 'agent_knocks' || renamed
            ELSE 'shared_model_' || renamed END;
        EXECUTE format('ALTER TABLE %I RENAME CONSTRAINT %I TO %I', r.tab, r.name, renamed);
    END LOOP;
END $$;
