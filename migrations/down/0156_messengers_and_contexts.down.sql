-- The reverse of 0156_messengers_and_contexts.sql: run by hand (psql -f) together with the code before it, after
-- bin/backup.sh. Not applied by the migrator: it reads only the .sql files of migrations/ itself.
BEGIN;
UPDATE approval_bans SET key = replace(key, 'settings:set:HOME_MESSENGER', 'settings:set:HOME_CHANNEL') WHERE key ~ 'settings:set:HOME_MESSENGER';
UPDATE approval_grants SET key = replace(key, 'settings:set:HOME_MESSENGER', 'settings:set:HOME_CHANNEL') WHERE key ~ 'settings:set:HOME_MESSENGER';
UPDATE settings SET key = 'HOME_CHANNEL' WHERE key = 'HOME_MESSENGER';
UPDATE grant_requests SET items = replace(items::text, '"public_channel_post"', '"channel_post"')::jsonb WHERE items::text ~ '"public_channel_post"';
UPDATE project_policies SET policy = replace(policy::text, '"public_channel_post"', '"channel_post"')::jsonb WHERE policy::text ~ '"public_channel_post"';
UPDATE roles SET policy = replace(policy::text, '"public_channel_post"', '"channel_post"')::jsonb WHERE policy::text ~ '"public_channel_post"';
UPDATE member_policies SET policy = replace(policy::text, '"public_channel_post"', '"channel_post"')::jsonb WHERE policy::text ~ '"public_channel_post"';
UPDATE approvals SET grant_key = regexp_replace(grant_key, '(^|\|)(tool|tool-grant):public_channel_post($|\|)', '\1\2:channel_post\3', 'g'),
    tool = CASE tool WHEN 'public_channel_post' THEN 'channel_post' ELSE tool END
WHERE status = 'pending' AND (grant_key ~ 'public_channel_post' OR tool = 'public_channel_post');
UPDATE approval_bans SET key = regexp_replace(key, '(^|\|)(tool|tool-grant):public_channel_post($|\|)', '\1\2:channel_post\3', 'g')
WHERE key ~ 'public_channel_post' AND key !~ '\*';
UPDATE approval_grants SET key = regexp_replace(key, '(^|\|)(tool|tool-grant):public_channel_post($|\|)', '\1\2:channel_post\3', 'g')
WHERE key ~ 'public_channel_post';

ALTER TABLE reasoning_efforts DROP CONSTRAINT IF EXISTS reasoning_efforts_kind_check;
UPDATE reasoning_efforts SET kind = 'owners' WHERE kind = 'global';
ALTER TABLE reasoning_efforts ADD CONSTRAINT reasoning_efforts_kind_check CHECK (kind IN ('owners', 'project', 'member'));
ALTER TABLE mcp_install_contexts DROP CONSTRAINT IF EXISTS mcp_install_contexts_context_check;
UPDATE mcp_install_contexts SET context = 'owners' WHERE context = 'global';
ALTER TABLE mcp_install_contexts ADD CONSTRAINT mcp_install_contexts_context_check CHECK (context ~ '^(owners|member:[0-9]+|project:[0-9]+)$');
ALTER TABLE mcp_connections DROP CONSTRAINT IF EXISTS mcp_connections_context_check;
UPDATE mcp_connections SET context = 'owners' WHERE context = 'global';
ALTER TABLE mcp_connections ADD CONSTRAINT mcp_connections_context_check CHECK (context ~ '^(owners|member:[0-9]+|project:[0-9]+)$');
UPDATE runs SET effort_scope = 'owners' WHERE effort_scope = 'global';
UPDATE http_cookies SET scope = 'owners' WHERE scope = 'global';
UPDATE secret_inheritance SET context = 'owners' WHERE context = 'global';
UPDATE machine_doors SET context = 'owners' WHERE context = 'global';
UPDATE machine_directions SET context = 'owners' WHERE context = 'global';
UPDATE conversations SET context = 'owners' WHERE context = 'global';

DO $$
DECLARE r record;
DECLARE renamed text;
BEGIN
    FOR r IN SELECT con.conname AS name, cl.relname AS tab FROM pg_constraint con JOIN pg_class cl ON cl.oid = con.conrelid
             JOIN pg_namespace n ON n.oid = cl.relnamespace
             WHERE n.nspname = current_schema() AND con.contype NOT IN ('p', 'u')
               AND con.conname ~ '^(public_channels|public_channel_posts|project_places|project_watches|peer_posts|answer_deliveries)|messenger' LOOP
        renamed := regexp_replace(r.name, '(?<!^)messenger', 'channel', 'g');
        renamed := regexp_replace(regexp_replace(regexp_replace(regexp_replace(regexp_replace(regexp_replace(renamed,
            '^public_channel_posts', 'channel_posts'), '^public_channels', 'chat_channels'), '^project_places', 'chat_projects'),
            '^project_watches', 'project_subscriptions'), '^peer_posts', 'agent_posts'), '^answer_deliveries', 'delivery_obligations');
        IF renamed <> r.name THEN
            EXECUTE format('ALTER TABLE %I RENAME CONSTRAINT %I TO %I', r.tab, r.name, renamed);
        END IF;
    END LOOP;
    FOR r IN SELECT c.relname AS name, c.relkind AS kind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = current_schema() AND c.relkind IN ('i', 'S')
               AND c.relname ~ '^(public_channels|public_channel_posts|project_places|project_watches|peer_posts|answer_deliveries)|messenger' LOOP
        renamed := regexp_replace(r.name, '(?<!^)messenger', 'channel', 'g');
        renamed := regexp_replace(regexp_replace(regexp_replace(regexp_replace(regexp_replace(regexp_replace(renamed,
            '^public_channel_posts', 'channel_posts'), '^public_channels', 'chat_channels'), '^project_places', 'chat_projects'),
            '^project_watches', 'project_subscriptions'), '^peer_posts', 'agent_posts'), '^answer_deliveries', 'delivery_obligations');
        IF renamed <> r.name THEN
            IF r.kind = 'S' THEN
                EXECUTE format('ALTER SEQUENCE %I RENAME TO %I', r.name, renamed);
            ELSE
                EXECUTE format('ALTER INDEX %I RENAME TO %I', r.name, renamed);
            END IF;
        END IF;
    END LOOP;
END $$;

ALTER TABLE answer_deliveries RENAME TO delivery_obligations;
ALTER TABLE peer_posts RENAME TO agent_posts;
ALTER TABLE project_watches RENAME TO project_subscriptions;
ALTER TABLE project_places RENAME TO chat_projects;
ALTER TABLE public_channel_posts RENAME TO channel_posts;
ALTER TABLE public_channels RENAME TO chat_channels;

ALTER TABLE run_messages RENAME COLUMN messenger TO channel;
ALTER TABLE place_streams RENAME COLUMN messenger TO channel;
ALTER TABLE place_feed RENAME COLUMN messenger TO channel;
ALTER TABLE messenger_accounts RENAME COLUMN messenger TO channel;
ALTER TABLE message_relays RENAME COLUMN messenger TO channel;
ALTER TABLE link_pending RENAME COLUMN messenger TO channel;
ALTER TABLE link_attempts RENAME COLUMN messenger TO channel;
ALTER TABLE jobs RENAME COLUMN messenger TO channel;
ALTER TABLE group_talk RENAME COLUMN messenger TO channel;
ALTER TABLE group_ignores RENAME COLUMN messenger TO channel;
ALTER TABLE delivery_obligations RENAME COLUMN messenger TO channel;
ALTER TABLE conversations RENAME COLUMN messenger TO channel;
ALTER TABLE chat_projects RENAME COLUMN messenger TO channel;
ALTER TABLE chat_groups RENAME COLUMN messenger TO channel;
ALTER TABLE chat_channels RENAME COLUMN messenger TO channel;
ALTER TABLE channel_posts RENAME COLUMN messenger TO channel;
ALTER TABLE account_links RENAME COLUMN messenger TO channel;
ALTER TABLE a2a_outgoing RENAME COLUMN messenger TO channel;
DELETE FROM schema_migrations WHERE version = 156;
COMMIT;
