-- The reverse of 0154_agent_owner_names.sql: run by hand (psql -f) before migrations/down/0153, after bin/backup.sh.
BEGIN;
UPDATE settings SET key = 'OWNER_TIMEZONE' WHERE key = 'AGENT_OWNER_TIMEZONE';
UPDATE settings SET key = 'TELEGRAM_ADMIN_ID' WHERE key = 'TELEGRAM_AGENT_OWNER_ID';
UPDATE settings SET key = 'SLACK_ADMIN_ID' WHERE key = 'SLACK_AGENT_OWNER_ID';
UPDATE approval_grants SET key = replace(replace(replace(key, 'settings:set:AGENT_OWNER_TIMEZONE', 'settings:set:OWNER_TIMEZONE'),
    'settings:set:TELEGRAM_AGENT_OWNER_ID', 'settings:set:TELEGRAM_ADMIN_ID'), 'settings:set:SLACK_AGENT_OWNER_ID', 'settings:set:SLACK_ADMIN_ID')
WHERE key ~ 'settings:set:(AGENT_OWNER_TIMEZONE|TELEGRAM_AGENT_OWNER_ID|SLACK_AGENT_OWNER_ID)';
UPDATE approval_bans SET key = replace(replace(replace(key, 'settings:set:AGENT_OWNER_TIMEZONE', 'settings:set:OWNER_TIMEZONE'),
    'settings:set:TELEGRAM_AGENT_OWNER_ID', 'settings:set:TELEGRAM_ADMIN_ID'), 'settings:set:SLACK_AGENT_OWNER_ID', 'settings:set:SLACK_ADMIN_ID')
WHERE key ~ 'settings:set:(AGENT_OWNER_TIMEZONE|TELEGRAM_AGENT_OWNER_ID|SLACK_AGENT_OWNER_ID)';
DO $$
DECLARE r record;
BEGIN
    FOR r IN SELECT con.conname AS name, cl.relname AS tab FROM pg_constraint con JOIN pg_class cl ON cl.oid = con.conrelid
             JOIN pg_namespace n ON n.oid = cl.relnamespace
             WHERE n.nspname = current_schema() AND con.contype NOT IN ('p', 'u')
               AND (con.conname LIKE 'agent_ownership_transfers%' OR con.conname LIKE 'agent_owner_card%') LOOP
        EXECUTE format('ALTER TABLE %I RENAME CONSTRAINT %I TO %I', r.tab, r.name, substr(r.name, 7));
    END LOOP;
    FOR r IN SELECT c.relname AS name, c.relkind AS kind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = current_schema() AND c.relkind IN ('i', 'S')
               AND (c.relname LIKE 'agent_ownership_transfers%' OR c.relname LIKE 'agent_owner_card%') LOOP
        IF r.kind = 'S' THEN
            EXECUTE format('ALTER SEQUENCE %I RENAME TO %I', r.name, substr(r.name, 7));
        ELSE
            EXECUTE format('ALTER INDEX %I RENAME TO %I', r.name, substr(r.name, 7));
        END IF;
    END LOOP;
END $$;
ALTER TABLE skill_edits RENAME COLUMN member_id TO owner_id;
ALTER TABLE a2a_files RENAME COLUMN member_id TO owner_id;
ALTER TABLE secret_inheritance RENAME COLUMN project_owner_by TO owner_by;
ALTER TABLE secret_inheritance RENAME COLUMN project_owner TO owner;
ALTER TABLE agent_owner_card_copies RENAME TO owner_card_copies;
ALTER TABLE agent_owner_cards RENAME TO owner_cards;
ALTER TABLE agent_ownership_transfers RENAME TO ownership_transfers;
DELETE FROM schema_migrations WHERE version = 154;
COMMIT;
