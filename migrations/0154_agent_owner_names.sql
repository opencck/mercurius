-- The owner named with its qualifier: the transfers and the cards of the owners of the agent, the layer of a project
-- owner's secrets; a file or a skill edit points to the member it belongs to. The reverse one lies in migrations/down/.
-- spec: brief/glossary.md#люди-и-роли-в1
ALTER TABLE ownership_transfers RENAME TO agent_ownership_transfers;
ALTER TABLE owner_cards RENAME TO agent_owner_cards;
ALTER TABLE owner_card_copies RENAME TO agent_owner_card_copies;
ALTER TABLE secret_inheritance RENAME COLUMN owner TO project_owner;
ALTER TABLE secret_inheritance RENAME COLUMN owner_by TO project_owner_by;
ALTER TABLE a2a_files RENAME COLUMN owner_id TO member_id;
ALTER TABLE skill_edits RENAME COLUMN owner_id TO member_id;
DO $$
DECLARE r record;
BEGIN
    FOR r IN SELECT c.relname AS name, c.relkind AS kind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = current_schema() AND c.relkind IN ('i', 'S')
               AND (c.relname LIKE 'ownership_transfers%' OR c.relname LIKE 'owner_card%') LOOP
        IF r.kind = 'S' THEN
            EXECUTE format('ALTER SEQUENCE %I RENAME TO %I', r.name, 'agent_' || r.name);
        ELSE
            EXECUTE format('ALTER INDEX %I RENAME TO %I', r.name, 'agent_' || r.name);
        END IF;
    END LOOP;
    FOR r IN SELECT con.conname AS name, cl.relname AS tab FROM pg_constraint con JOIN pg_class cl ON cl.oid = con.conrelid
             JOIN pg_namespace n ON n.oid = cl.relnamespace
             WHERE n.nspname = current_schema() AND con.contype NOT IN ('p', 'u')
               AND (con.conname LIKE 'ownership_transfers%' OR con.conname LIKE 'owner_card%') LOOP
        EXECUTE format('ALTER TABLE %I RENAME CONSTRAINT %I TO %I', r.tab, r.name, 'agent_' || r.name);
    END LOOP;
END $$;

-- the settings named after the owner of the agent, and the grants to set them
UPDATE settings SET key = 'AGENT_OWNER_TIMEZONE' WHERE key = 'OWNER_TIMEZONE';
UPDATE settings SET key = 'TELEGRAM_AGENT_OWNER_ID' WHERE key = 'TELEGRAM_ADMIN_ID';
UPDATE settings SET key = 'SLACK_AGENT_OWNER_ID' WHERE key = 'SLACK_ADMIN_ID';
UPDATE approval_grants SET key = replace(replace(replace(key, 'settings:set:OWNER_TIMEZONE', 'settings:set:AGENT_OWNER_TIMEZONE'),
    'settings:set:TELEGRAM_ADMIN_ID', 'settings:set:TELEGRAM_AGENT_OWNER_ID'), 'settings:set:SLACK_ADMIN_ID', 'settings:set:SLACK_AGENT_OWNER_ID')
WHERE key ~ 'settings:set:(OWNER_TIMEZONE|TELEGRAM_ADMIN_ID|SLACK_ADMIN_ID)';
UPDATE approval_bans SET key = replace(replace(replace(key, 'settings:set:OWNER_TIMEZONE', 'settings:set:AGENT_OWNER_TIMEZONE'),
    'settings:set:TELEGRAM_ADMIN_ID', 'settings:set:TELEGRAM_AGENT_OWNER_ID'), 'settings:set:SLACK_ADMIN_ID', 'settings:set:SLACK_AGENT_OWNER_ID')
WHERE key ~ 'settings:set:(OWNER_TIMEZONE|TELEGRAM_ADMIN_ID|SLACK_ADMIN_ID)';
